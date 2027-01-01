<?php

namespace App\Modules;

use App\Audit\Audit;
use App\Commitments\ResumeCommitments;
use App\Enums\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single answer to "is this module on?", and the only writer of it.
 * Bound as scoped, so the choices are read once per request or queued job.
 *
 * Only explicit choices are stored ({"payroll": false}); a module that isn't
 * listed follows its default, so a new one can ship turned off.
 */
final class Modules
{
    public const KEY = 'modules';

    /** @var array<string, bool>|null */
    private ?array $choices = null;

    /** On by choice or default, and so is everything it needs. */
    public static function on(Module $module): bool
    {
        return self::isOn($module, app(self::class)->choices());
    }

    /** Whether the permission means anything now: it is core, or its module is on. */
    public static function allow(Permission $permission): bool
    {
        $module = $permission->module();

        return $module === null || self::on($module);
    }

    /** @return list<Module> */
    public static function enabled(): array
    {
        return array_values(array_filter(Module::cases(), self::on(...)));
    }

    /**
     * Every module => on or off, for the frontend.
     *
     * @return array<string, bool>
     */
    public static function flags(): array
    {
        $flags = [];
        foreach (Module::cases() as $module) {
            $flags[$module->value] = self::on($module);
        }

        return $flags;
    }

    /**
     * Turn a module on or off for everyone. Owners only; nothing is deleted.
     * Unfinished work blocks turning it off (OpenWork).
     *
     * @param  bool  $withNeeded  turn on what it needs too, instead of refusing
     */
    public function set(Module $module, bool $on, User $actor, bool $withNeeded = false): void
    {
        if (! $actor->access()->isOwner) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($module, $on, $actor, $withNeeded) {
            // One row, locked: two switches at once can't leave a module on
            // without what it needs.
            DB::table('settings')->insertOrIgnore(['key' => self::KEY, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            $choices = self::clean(Setting::query()->whereKey(self::KEY)->lockForUpdate()->firstOrFail()->value);
            $this->change($module, $on, $actor, $withNeeded, $choices);
        });

        $this->choices = null;
    }

    /**
     * @param  array<string, bool>  $choices
     * @return array<string, bool> the choices after it
     */
    private function change(Module $module, bool $on, User $actor, bool $withNeeded, array $choices): array
    {
        if ($on && $withNeeded) {
            foreach ($module->requires() as $needed) {
                $choices = $this->change($needed, true, $actor, true, $choices);
            }
        }

        // The stored choice too: one that is off only because something it
        // needs is off must not come back with it.
        $was = self::isOn($module, $choices);
        if ($was === $on && ($choices[$module->value] ?? $module->onByDefault()) === $on) {
            return $choices;
        }

        $conflicts = array_filter(
            $on ? $module->requires() : $module->requiredBy(),
            fn (Module $other) => self::isOn($other, $choices) !== $on,
        );
        if ($conflicts !== []) {
            $names = implode(', ', array_map(fn (Module $m) => $m->label(), $conflicts));
            throw ValidationException::withMessages(['module' => $on
                ? __('Turn these on first: :modules.', ['modules' => $names])
                : __('Turn these off first: :modules.', ['modules' => $names])]);
        }
        if (! $on && $was && ($open = OpenWork::of($module))['total'] > 0) {
            throw ValidationException::withMessages(['module' => __(':module has unfinished work (:n). Finish this first: :first.', [
                'module' => $module->label(), 'n' => $open['total'], 'first' => $open['items'][0]['label'],
            ])]);
        }

        $choices[$module->value] = $on;
        Settings::set(self::KEY, $choices);
        Audit::log($on ? 'module_turned_on' : 'module_turned_off', null, ['module' => $module->value], $actor, 'admin');
        if ($on && $module === Module::Commitments) {
            app(ResumeCommitments::class)->handle();
        }

        return $choices;
    }

    /** @return array<string, bool> */
    private function choices(): array
    {
        return $this->choices ??= self::clean(Settings::get(self::KEY));
    }

    /** @param  array<string, bool>  $choices */
    private static function isOn(Module $module, array $choices): bool
    {
        if (! ($choices[$module->value] ?? $module->onByDefault())) {
            return false;
        }

        return array_all($module->requires(), fn (Module $needed) => self::isOn($needed, $choices));
    }

    /**
     * Keys this version doesn't know are kept (they matter again after an
     * upgrade), anything that isn't a yes or no is dropped.
     *
     * @return array<string, bool>
     */
    private static function clean(mixed $stored): array
    {
        return is_array($stored) ? array_filter($stored, is_bool(...)) : [];
    }
}
