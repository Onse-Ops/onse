<?php

namespace App\People;

use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Support\Pdf\PdfStamper;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Signature boxes on an uploaded PDF: which signer (by position), which
 * page, what goes in (signature, name, date) and where, in fractions of the
 * page as displayed (0–1, origin top left). Stamped into a copy when the
 * last signer signs (AgreementDocuments::stampSigned, after the commit).
 *
 * @phpstan-type Placement array{signer: int, kind: string, page: int, x: float, y: float, w: float, h: float}
 */
final class SignaturePlacements
{
    public const KINDS = ['signature', 'name', 'date'];

    public const MAX = 100;

    /** Smallest box: about 6 pt high on an A4 page. */
    private const MIN_SIZE = 0.005;

    public function __construct(private readonly PdfStamper $stamper) {}

    /**
     * Check boxes against the agreement's file and signers.
     *
     * @param  list<array<string, mixed>>  $input
     * @return list<Placement>
     */
    public function validated(Agreement $agreement, array $input, string $pdf): array
    {
        if (count($input) > self::MAX) {
            throw ValidationException::withMessages(['placements' => __('Too many boxes: at most :max.', ['max' => self::MAX])]);
        }
        $pages = 0;
        if ($input !== []) {
            if (! $this->stamper->available()) {
                throw ValidationException::withMessages(['placements' => __('Signature boxes cannot be stamped on this server (qpdf is missing). Signatures go on the certificate page.')]);
            }
            if ($this->stamper->requiresPassword($pdf)) {
                throw ValidationException::withMessages(['placements' => __('This PDF is protected with a password. Upload a copy without one to place signatures on it.')]);
            }
            try {
                $pages = $this->stamper->pageCount($pdf);
            } catch (RuntimeException $e) {
                // A file qpdf cannot read can't be stamped either.
                report($e);
                throw ValidationException::withMessages(['placements' => __('The document could not be shown.')]);
            }
        }
        $signers = $agreement->signers()->get()->keyBy('position');

        $placements = [];
        foreach ($input as $i => $box) {
            $signer = $signers->get((int) ($box['signer'] ?? 0));
            $page = (int) ($box['page'] ?? 0);
            [$x, $y, $w, $h] = array_map(fn (string $k) => round((float) ($box[$k] ?? -1), 5), ['x', 'y', 'w', 'h']);
            $message = match (true) {
                ! $signer instanceof AgreementSigner => __('Choose a signer of this agreement.'),
                $signer->signed_outside => __(':name already signed this file; their boxes stay empty.', ['name' => $signer->name]),
                ! in_array($box['kind'] ?? null, self::KINDS, true) => __('Choose what goes in the box.'),
                $page < 1 || $page > $pages => __('The document has no such page.'),
                $w < self::MIN_SIZE || $h < self::MIN_SIZE || $x < 0 || $y < 0 || $x + $w > 1.0001 || $y + $h > 1.0001 => __('Keep the box inside the page.'),
                default => null,
            };
            if ($message !== null) {
                throw ValidationException::withMessages(["placements.$i" => $message]);
            }
            $placements[] = ['signer' => $signer->position, 'kind' => (string) $box['kind'], 'page' => $page, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }

        return $placements;
    }

    /**
     * Signers signing in Onse who have no signature box, when there are boxes
     * (without any, the signatures go on the certificate only).
     *
     * @param  Collection<int, AgreementSigner>  $signers
     * @return list<string>
     */
    public static function signersWithoutSignature(Agreement $agreement, Collection $signers): array
    {
        $placements = $agreement->placements ?? [];
        if ($placements === []) {
            return [];
        }
        $signed = collect($placements)->where('kind', 'signature')->pluck('signer')->all();

        return array_values($signers->reject(fn (AgreementSigner $s) => $s->signed_outside || in_array($s->position, $signed, true))
            ->map(fn (AgreementSigner $s) => $s->name)->all());
    }

    /**
     * The overlay of one page: each box filled from its signer, sized in points.
     *
     * @param  Collection<int, AgreementSigner>  $signers
     */
    public function overlay(Agreement $agreement, Collection $signers, int $page, float $width, float $height): string
    {
        $byPosition = $signers->keyBy('position');
        $boxes = [];
        foreach ($agreement->placements ?? [] as $box) {
            $signer = $byPosition->get($box['signer']);
            if ($box['page'] !== $page || ! $signer instanceof AgreementSigner || $signer->status !== 'signed' || $signer->signature_type === 'outside') {
                continue;
            }
            $w = $box['w'] * $width;
            $h = $box['h'] * $height;
            $boxes[] = ['left' => $box['x'] * $width, 'top' => $box['y'] * $height, 'width' => $w, 'height' => $h, ...$this->content($box['kind'], $signer, $w, $h)];
        }

        return view('agreements.stamp', ['boxes' => $boxes])->render();
    }

    /** @return array{image?: string, imageWidth?: float, imageHeight?: float, text?: string, italic?: bool, fontSize?: float} */
    private function content(string $kind, AgreementSigner $signer, float $w, float $h): array
    {
        $name = (string) ($signer->typed_name ?: $signer->name);
        if ($kind === 'signature' && $signer->signature_type === 'drawn' && $signer->signature_image) {
            $png = base64_decode((string) preg_replace('#^data:image/png;base64,#', '', $signer->signature_image), true);
            $size = $png !== false ? @getimagesizefromstring($png) : false;
            if ($size !== false && $size[0] > 0 && $size[1] > 0) {
                // Fit inside the box, keeping its proportions.
                $scale = min($w / $size[0], $h / $size[1]);

                return ['image' => $signer->signature_image, 'imageWidth' => $size[0] * $scale, 'imageHeight' => $size[1] * $scale];
            }
        }
        $text = match ($kind) {
            // Dates in ISO form: unambiguous in any language.
            'date' => (string) $signer->signed_at?->toDateString(),
            default => $name,
        };

        return ['text' => $text, 'italic' => $kind === 'signature', 'fontSize' => self::fontSize($text, $w, $h)];
    }

    /** As large as fits: about 70% of the height, and the text's width within the box. */
    private static function fontSize(string $text, float $w, float $h): float
    {
        $byWidth = $w / max(1, mb_strlen($text) * 0.55);

        return round(max(4, min($h * 0.7, $byWidth, 28)), 2);
    }
}
