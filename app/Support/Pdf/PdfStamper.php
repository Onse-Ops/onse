<?php

namespace App\Support\Pdf;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Draws on existing PDFs with qpdf (config onse.qpdf): page count and size,
 * stamping overlay pages onto chosen pages, appending pages. The input is
 * never changed; every call returns new bytes. Page rotation is flattened
 * first, so positions measured on the page as displayed land in the right
 * place.
 */
final class PdfStamper
{
    private ?bool $available = null;

    public function available(): bool
    {
        // Checked once in a while, not on every page view.
        return $this->available ??= Cache::remember('qpdf-available:'.md5($this->binary()), 600, fn () => Process::run([$this->binary(), '--version'])->successful());
    }

    public function pageCount(string $pdf): int
    {
        return $this->withFiles(['in.pdf' => $pdf], fn (string $dir) => (int) trim($this->qpdf(['--show-npages', "$dir/in.pdf"])));
    }

    /** Opening it needs a password: it can't be read, let alone stamped. */
    public function requiresPassword(string $pdf): bool
    {
        return $this->withFiles(['in.pdf' => $pdf], fn (string $dir) => Process::run([$this->binary(), '--requires-password', "$dir/in.pdf"])->exitCode() === 0);
    }

    /** It carries a digital (certificate) signature, which any change to the file breaks. */
    public function hasDigitalSignature(string $pdf): bool
    {
        return str_contains($pdf, '/ByteRange') && preg_match('#/Type\s*/Sig\b#', $pdf) === 1;
    }

    /**
     * Stamp overlays onto pages: `$overlay(page, width, height)` returns the
     * HTML of a transparent page that size (in points), or null to leave
     * the page alone. Pages are numbered from 1.
     *
     * @param  list<int>  $pages
     * @param  callable(int, float, float): string  $overlay
     */
    public function stamp(string $pdf, array $pages, callable $overlay): string
    {
        return $this->withFiles(['in.pdf' => $pdf], function (string $dir) use ($pages, $overlay) {
            $this->qpdf(["$dir/in.pdf", '--flatten-rotation', "$dir/flat.pdf"]);
            [$source, $sizes] = $this->untrimmed("$dir/flat.pdf", "$dir/untrimmed.pdf", "$dir/trim.json");

            $args = [$source];
            foreach (array_unique($pages) as $page) {
                if (! isset($sizes[$page])) {
                    throw new RuntimeException("The document has no page $page.");
                }
                [$width, $height] = $sizes[$page];
                $file = "$dir/overlay-$page.pdf";
                File::put($file, SafePdf::html($overlay($page, $width, $height), $width, $height));
                array_push($args, '--overlay', $file, "--to=$page", '--');
            }
            $args[] = "$dir/out.pdf";
            $this->qpdf($args);

            return File::get("$dir/out.pdf");
        });
    }

    /** The pages of `$extra` added after those of `$pdf`. */
    public function append(string $pdf, string $extra): string
    {
        return $this->withFiles(['a.pdf' => $pdf, 'b.pdf' => $extra], function (string $dir) {
            $this->qpdf(['--empty', '--pages', "$dir/a.pdf", "$dir/b.pdf", '--', "$dir/out.pdf"]);

            return File::get("$dir/out.pdf");
        });
    }

    /**
     * qpdf fits an overlay into the page's trim box, while positions are
     * measured on the visible (crop) box: where a page's trim box differs,
     * it is set to the crop box in a copy. Returns the file to stamp and
     * the visible size of each page in points, by page number.
     *
     * @return array{string, array<int, array{float, float}>}
     */
    private function untrimmed(string $file, string $out, string $json): array
    {
        $raw = $this->qpdf(['--json=2', '--json-key=pages', '--json-key=qpdf', $file]);
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $objects = (array) ($data['qpdf'][1] ?? []);
        $resolve = function (mixed $value) use ($objects): mixed {
            return is_string($value) && preg_match('/^\d+ \d+ R$/', $value) === 1 ? ($objects["obj:$value"]['value'] ?? null) : $value;
        };
        // Boxes are inheritable: walk up the page tree.
        $inherited = function (mixed $node, string $key) use ($resolve): mixed {
            for ($depth = 0; is_array($node) && $depth < 32; $depth++) {
                if (($value = $resolve($node[$key] ?? null)) !== null) {
                    return $value;
                }
                $node = $resolve($node['/Parent'] ?? null);
            }

            return null;
        };

        $sizes = [];
        $retrim = [];
        foreach ((array) ($data['pages'] ?? []) as $i => $page) {
            $ref = (string) ($page['object'] ?? '');
            $node = $resolve($ref);
            $box = $inherited($node, '/CropBox') ?? $inherited($node, '/MediaBox');
            if (! is_array($box) || count($box) !== 4) {
                throw new RuntimeException('A page has no size.');
            }
            $box = array_map(fn ($n) => (float) $resolve($n), array_values($box));
            $box = [min($box[0], $box[2]), min($box[1], $box[3]), max($box[0], $box[2]), max($box[1], $box[3])];
            $sizes[$i + 1] = [$box[2] - $box[0], $box[3] - $box[1]];

            $trim = is_array($node) ? $resolve($node['/TrimBox'] ?? null) : null;
            if (is_array($trim) && array_map(fn ($n) => round((float) $resolve($n), 3), array_values($trim)) !== array_map(fn ($n) => round($n, 3), $box)) {
                $retrim[$ref] = $box;
            }
        }
        if ($retrim === []) {
            return [$file, $sizes];
        }

        // Rewritten from an object decode, so empty dictionaries stay dictionaries.
        $whole = json_decode($raw, false, flags: JSON_THROW_ON_ERROR);
        $update = [];
        foreach ($retrim as $ref => $box) {
            $dict = $whole->qpdf[1]->{"obj:$ref"}->value;
            $dict->{'/TrimBox'} = $box;
            $update["obj:$ref"] = ['value' => $dict];
        }
        File::put($json, json_encode(['qpdf' => [['jsonversion' => 2], $update]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->qpdf([$file, "--update-from-json=$json", $out]);

        return [$out, $sizes];
    }

    /** @param  list<string>  $args */
    private function qpdf(array $args): string
    {
        $result = Process::timeout(120)->run([$this->binary(), ...$args]);
        // 3 = succeeded with warnings (common with slightly broken files).
        if (! in_array($result->exitCode(), [0, 3], true)) {
            throw new RuntimeException('qpdf failed: '.trim($result->errorOutput()));
        }

        return $result->output();
    }

    /**
     * Run with the given files written to a private temporary folder,
     * removed afterwards whatever happens.
     *
     * @template T
     *
     * @param  array<string, string>  $files
     * @param  callable(string): T  $run
     * @return T
     */
    private function withFiles(array $files, callable $run): mixed
    {
        $dir = storage_path('framework/pdf/'.Str::random(32));
        File::ensureDirectoryExists($dir, 0700);
        try {
            foreach ($files as $name => $contents) {
                File::put("$dir/$name", $contents);
            }

            return $run($dir);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function binary(): string
    {
        return (string) config('onse.qpdf');
    }
}
