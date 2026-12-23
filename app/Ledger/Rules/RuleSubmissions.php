<?php

namespace App\Ledger\Rules;

use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\EntryAttachments;
use App\Ledger\LedgerException;
use App\Models\JournalEntry;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use App\Notifications\EntryToReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Recording by a rule for someone else to post: people without finance
 * access send it in from their portal, always as a draft, and finance is
 * told. They see their own submissions, never the books.
 */
final class RuleSubmissions
{
    public function __construct(private readonly RecordByRule $record) {}

    /**
     * Record a new entry with its files.
     *
     * @param  array<string, mixed>  $values
     * @param  list<UploadedFile>  $files
     */
    public function submit(PostingRule $rule, PostingRuleVersion $version, CarbonImmutable $date, ?string $description, array $values, User $user, bool $post, array $files): JournalEntry
    {
        $mayPost = $user->can(Permission::FinancePost->value, $rule->entity_id);

        return DB::transaction(function () use ($rule, $version, $date, $description, $values, $user, $post, $files, $mayPost) {
            // It may have been changed, turned off or unshared since the form was opened.
            $now = PostingRule::query()->whereKey($rule->id)->lockForUpdate()->first();
            if ($now === null || ! PostingRules::canUse($user, $now)) {
                throw new LedgerException(__('This rule was changed meanwhile. Reload the page and check the entry again.'), 'entry');
            }
            $entry = $this->record->handle($rule, $version, $date, $description, $values, $user, $post && $mayPost);
            EntryAttachments::add($entry, $files, $user);
            if (! $mayPost) {
                $reviewers = User::query()->humans()->where('is_active', true)->whereKeyNot($user->id)->get()
                    ->filter(fn (User $u) => $u->can(Permission::FinancePost->value, $rule->entity_id));
                // Saved already: a mail outage must not look like a failure, or they would send it twice.
                DB::afterCommit(fn () => rescue(fn () => Notification::send($reviewers, new EntryToReview($entry, $user->name, $rule->name))));
            }

            return $entry;
        });
    }

    /**
     * The portal's card: rules shared with $user, and what they sent lately.
     *
     * @return array{rules: list<array<string, mixed>>, sent: list<array<string, mixed>>}
     */
    public function for(User $user): array
    {
        return [
            'rules' => array_values(PostingRules::usableBy($user)->whereHas('sharedWith', fn ($q) => $q->whereKey($user->id))->with('entity:id,name')->get()
                ->map(fn (PostingRule $r) => ['id' => $r->id, 'name' => $r->name, 'description' => $r->description, 'entity' => $r->entity->name])->all()),
            'sent' => array_values(JournalEntry::query()->where('type', JournalType::Rule)->where('created_by', $user->id)
                ->withExists('reversedBy as is_reversed')->orderByDesc('id')->limit(10)->get()
                ->map(fn (JournalEntry $e) => [
                    'id' => $e->id, 'date' => $e->date->toDateString(), 'description' => $e->description,
                    'status' => $e->getAttribute('is_reversed') ? 'reversed' : ($e->isPosted() ? 'posted' : 'waiting'),
                ])->all()),
        ];
    }
}
