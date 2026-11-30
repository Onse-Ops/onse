<?php

namespace App\Support;

use App\Ledger\LedgerException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs a list of items, each in its own savepoint, and reports every item
 * (ok + what was created, or why it failed). Shared by the MCP bulk tools
 * and the REST API.
 *  - dry_run: check everything, save nothing;
 *  - atomic:  all items or none.
 */
final class BatchRunner
{
    /**
     * @param  array<int, mixed>  $items
     * @param  Closure(array<string, mixed>, int): array<string, mixed>  $handle
     * @param  (Closure(Throwable, array<string, mixed>): (array<string, mixed>|null))|null  $recover  maps an unexpected error to a result (null: report it)
     * @return array{dry_run: bool, saved: bool, ok: int, failed: int, results: list<array<string, mixed>>}
     */
    public static function run(array $items, Closure $handle, bool $dryRun = false, bool $atomic = false, ?Closure $recover = null): array
    {
        $results = [];
        $failed = 0;
        if ($dryRun || $atomic) {
            DB::beginTransaction();
        }
        try {
            foreach ($items as $i => $item) {
                try {
                    $out = DB::transaction(fn () => $handle(is_array($item) ? $item : [], $i));
                    $results[] = ['index' => $i, 'ok' => true, ...$out];
                } catch (LedgerException $e) {
                    $failed++;
                    $results[] = ['index' => $i, 'ok' => false, 'error' => "{$e->field}: {$e->getMessage()}"];
                } catch (ValidationException $e) {
                    $failed++;
                    $results[] = ['index' => $i, 'ok' => false, 'error' => collect($e->errors())->map(fn ($m, $k) => "{$k}: ".implode(' ', $m))->implode('; ')];
                } catch (AuthorizationException) {
                    $failed++;
                    $results[] = ['index' => $i, 'ok' => false, 'error' => __('You do not have access to this.')];
                } catch (Throwable $e) {
                    // The item's savepoint is rolled back; report it and go on.
                    $out = $recover !== null ? $recover($e, is_array($item) ? $item : []) : null;
                    if ($out !== null) {
                        $results[] = ['index' => $i, 'ok' => true, ...$out];

                        continue;
                    }
                    report($e);
                    $failed++;
                    $results[] = ['index' => $i, 'ok' => false, 'error' => __('This item could not be saved. Check its values.')];
                }
            }
            $finished = true;
        } finally {
            // Roll back unless every item was handled (an escaping error must
            // never commit a partial atomic batch).
            if ($dryRun || ($atomic && ($failed > 0 || ! isset($finished)))) {
                DB::rollBack();
            } elseif ($atomic) {
                DB::commit();
            }
        }

        return [
            'dry_run' => $dryRun,
            'saved' => ! $dryRun && ! ($atomic && $failed > 0),
            'ok' => count($items) - $failed,
            'failed' => $failed,
            'results' => $results,
        ];
    }
}
