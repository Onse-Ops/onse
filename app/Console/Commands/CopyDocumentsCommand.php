<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copies every document from one disk to another (typically local → s3) and
 * points the records that name their disk (attachments, agreements) at the
 * new one. Nothing is deleted: the old disk keeps its copy until you remove
 * it. Safe to run again: files already there with the same size are skipped,
 * so a second run after switching DOCUMENTS_DISK picks up late uploads.
 */
class CopyDocumentsCommand extends Command
{
    protected $signature = 'documents:copy
        {to : The disk to copy documents to, e.g. s3}
        {--from=local : The disk they are on now}
        {--dry-run : List what would be copied without writing anything}';

    protected $description = 'Copy stored documents to another disk (e.g. local → s3) and repoint attachments and agreements';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->argument('to');
        $dry = (bool) $this->option('dry-run');

        if ($from === $to) {
            $this->error('The source and target disks are the same.');

            return self::FAILURE;
        }
        foreach ([$from, $to] as $name) {
            if (! is_array(config("filesystems.disks.{$name}"))) {
                $this->error("No disk named \"{$name}\" in config/filesystems.php.");

                return self::FAILURE;
            }
        }

        $source = Storage::disk($from);
        $target = Storage::disk($to);

        $copied = $skipped = $failed = 0;
        foreach ($source->allFiles() as $path) {
            if (str_starts_with(basename($path), '.')) {
                continue; // .gitignore and the like
            }

            try {
                $size = $source->size($path);
                if ($target->exists($path) && $target->size($path) === $size) {
                    $skipped++;

                    continue;
                }
                if ($dry) {
                    $this->line("would copy {$path}");
                    $copied++;

                    continue;
                }
                $this->copy($source, $target, $path);
                if ($target->size($path) !== $size) {
                    throw new \RuntimeException('size differs after copy');
                }
                $copied++;
                $this->line("copied {$path}", verbosity: 'v');
            } catch (Throwable $e) {
                $failed++;
                $this->error("failed {$path}: {$e->getMessage()}");
            }
        }

        $this->info(($dry ? 'Would copy' : 'Copied')." {$copied}, already there {$skipped}, failed {$failed}.");

        if ($failed > 0) {
            $this->warn('Records were not repointed. Fix the failures and run the command again.');

            return self::FAILURE;
        }

        if (! $dry) {
            $attachments = DB::table('attachments')->where('disk', $from)->update(['disk' => $to]);
            $agreements = DB::table('agreements')->where('disk', $from)->update(['disk' => $to]);
            $this->info("Repointed {$attachments} attachments and {$agreements} agreements to \"{$to}\".");
        }

        if (config('filesystems.documents') !== $to) {
            $this->line("Next: set DOCUMENTS_DISK={$to}, restart the app, queue and scheduler, then run this command once more to pick up files uploaded meanwhile. The files on \"{$from}\" stay until you delete them.");
        }

        return self::SUCCESS;
    }

    private function copy(Filesystem $source, Filesystem $target, string $path): void
    {
        $stream = $source->readStream($path);
        if (! is_resource($stream)) {
            throw new \RuntimeException('cannot read');
        }

        // The handle closes when it goes out of scope (the S3 client may
        // already have closed it, so no explicit fclose).
        if ($target->writeStream($path, $stream) === false) {
            throw new \RuntimeException('cannot write');
        }
    }
}
