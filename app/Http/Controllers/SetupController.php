<?php

namespace App\Http\Controllers;

use App\Actions\Admin\CreateUser;
use App\Auth\AuthSettings;
use App\Auth\PasswordLinks;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\Module;
use App\Modules\Modules;
use App\Setup\Setup;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The owner's first screens (App\Setup\Setup): one step at a time, all but the first can be skipped. */
class SetupController extends Controller
{
    /** Account types to choose from here; wallets and people's own money have their own screens. */
    private const TYPES = [MoneyAccountType::Bank, MoneyAccountType::Card, MoneyAccountType::Cash];

    public function show(Request $request, ?string $step = null): Response|RedirectResponse
    {
        $user = $this->owner($request);
        if (! Setup::waitsFor($user)) {
            return to_route('dashboard');
        }
        $steps = Edition::current()->setupSteps();
        $books = Setup::books();
        // Nothing can be set up before there are books, and there is one set to start with.
        $step = $books === null ? Setup::BOOKS : ($step === null || $step === Setup::BOOKS ? $this->after(Setup::BOOKS) : $step);
        if ($step === null) {
            return to_route('dashboard');
        }
        abort_unless(in_array($step, $steps, true), 404);

        return Inertia::render('setup', [
            'steps' => $steps,
            'step' => $step,
            'next' => $this->after($step),
            'books' => $books === null ? null : ['name' => $books->name, 'currency' => $books->functional_currency],
            'currencies' => Currency::query()->where('kind', 'fiat')->orderBy('code')->pluck('code'),
            'types' => array_map(fn (MoneyAccountType $t) => ['value' => $t->value, 'label' => $t->label()], self::TYPES),
            'accounts' => $books === null ? [] : MoneyAccount::query()->where('entity_id', $books->id)->orderBy('id')->get()
                ->map(fn (MoneyAccount $a) => ['name' => $a->name, 'currency' => $a->currency_code]),
            'crypto' => Modules::on(Module::Crypto),
            'roles' => $this->roles()->map(fn (Role $r) => ['id' => $r->id, 'label' => __($r->label), 'description' => $r->description === null ? null : __($r->description)])->values(),
            'people' => User::query()->humans()->whereKeyNot($user->id)->with('roleAssignments.role')->orderBy('id')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email,
                    'roles' => $u->roleAssignments->map(fn (RoleAssignment $a) => __($a->role->label))->unique()->values()]),
            'mailWorks' => PasswordLinks::mailWorks(),
        ]);
    }

    public function books(Request $request, Setup $setup): RedirectResponse
    {
        $this->open($request, Setup::BOOKS);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'currency' => ['required', Rule::exists('currencies', 'code')->where('kind', 'fiat')],
            'locale' => ['required', Rule::in(Locales::supported())],
        ]);
        $setup->createBooks($data['name'], $data['currency'], $data['locale']);

        return $this->next(Setup::BOOKS);
    }

    public function accounts(Request $request, Setup $setup): RedirectResponse
    {
        $user = $this->open($request, Setup::ACCOUNTS);
        /** @var array{accounts: list<array{name: string, type: string, currency_code: string, balance?: string|null, rate?: string|null}>} $data */
        $data = $request->validate([
            'accounts' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'accounts.*.name' => ['required', 'string', 'max:120'],
            'accounts.*.type' => ['required', Rule::in(array_column(self::TYPES, 'value'))],
            'accounts.*.currency_code' => ['required', Rule::exists('currencies', 'code')->where('kind', 'fiat')],
            'accounts.*.balance' => ['nullable', 'string', 'max:40'],
            'accounts.*.rate' => ['nullable', 'string', 'max:40'],
        ]);
        $setup->openAccounts($this->existing(), $data['accounts'], $user);

        return $this->next(Setup::ACCOUNTS);
    }

    public function crypto(Request $request, Modules $modules): RedirectResponse
    {
        $user = $this->open($request, Setup::CRYPTO);
        $modules->set(Module::Crypto, (bool) $request->validate(['crypto' => ['required', 'boolean']])['crypto'], $user);

        return $this->next(Setup::CRYPTO);
    }

    /** One person at a time; stays on the step, to add another. */
    public function people(Request $request, CreateUser $create): RedirectResponse
    {
        $user = $this->open($request, Setup::PEOPLE);
        $books = $this->existing();
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'role_id' => ['required', 'integer', Rule::in($this->roles()->pluck('id')->all())],
        ]);
        // In these books only: whoever adds private ones later decides who sees them.
        $added = $create->handle(
            ['name' => $data['name'], 'email' => $data['email'], 'locale' => app()->getLocale(), 'is_active' => true],
            [['role_id' => (int) $data['role_id'], 'entity_id' => $books->id]],
            $user,
        );

        if (AuthSettings::localAllowedFor($added->email)) {
            $link = PasswordLinks::send($added, $user);
            Inertia::flash('passwordLink', $link['link']);
            Inertia::flash('toast', $link['error'] !== null
                ? ['type' => 'error', 'message' => $link['error']]
                : ['type' => 'success', 'message' => $link['sent'] ? __('Invitation sent to :email.', ['email' => $added->email]) : __('User created.')]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('User created.')]);
        }

        return to_route('setup.show', Setup::PEOPLE);
    }

    public function finish(Request $request): RedirectResponse
    {
        $this->owner($request);
        $this->existing();
        Setup::finish();

        return to_route('dashboard');
    }

    private function owner(Request $request): User
    {
        abort_if(Edition::current()->setupSteps() === [], 404);
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->isOwner, 403);

        return $user;
    }

    /** For changing something: the step exists and setup isn't over. */
    private function open(Request $request, string $step): User
    {
        $user = $this->owner($request);
        abort_unless(in_array($step, Edition::current()->setupSteps(), true) && Setup::waitsFor($user), 404);

        return $user;
    }

    private function existing(): Entity
    {
        return Setup::books() ?? abort(404);
    }

    private function after(string $step): ?string
    {
        $steps = Edition::current()->setupSteps();

        return $steps[(int) array_search($step, $steps, true) + 1] ?? null;
    }

    private function next(string $step): RedirectResponse
    {
        $next = $this->after($step);
        if ($next === null) {
            Setup::finish();

            return to_route('dashboard');
        }

        return to_route('setup.show', $next);
    }

    /** @return Collection<int, Role> what this edition gives, short of owning it */
    private function roles(): Collection
    {
        $names = array_map(fn (SystemRole $r) => $r->value, array_filter(Edition::current()->systemRoles(), fn (SystemRole $r) => $r !== SystemRole::Owner));

        return Role::query()->whereIn('name', $names)->orderBy('id')->get()->toBase();
    }
}
