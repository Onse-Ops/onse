<?php

namespace App\Models;

use App\Documents\DocumentTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A kind of document (Settings → Document types). Documents store its `key`,
 * which never changes; built-in types have no `name` and show a translated
 * default until renamed. Read through DocumentTypes.
 *
 * @property int $id
 * @property string $key
 * @property string|null $name
 * @property bool $for_people agreements with people
 * @property bool $for_counterparties counterparty agreements and files
 * @property bool $for_companies company files
 * @property CarbonImmutable|null $archived_at
 */
class DocumentType extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'for_people', 'for_counterparties', 'for_companies'];

    protected function casts(): array
    {
        return [
            'for_people' => 'boolean',
            'for_counterparties' => 'boolean',
            'for_companies' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => DocumentTypes::flush());
        static::deleted(fn () => DocumentTypes::flush());
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('admin')->logOnly(['key', 'name', 'for_people', 'for_counterparties', 'for_companies', 'archived_at'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function label(): string
    {
        return $this->name ?? DocumentTypes::defaultLabel($this->key) ?? $this->key;
    }

    public function isBuiltIn(): bool
    {
        return DocumentTypes::defaultLabel($this->key) !== null;
    }

    public function offeredIn(string $area): bool
    {
        return match ($area) {
            DocumentTypes::PEOPLE => $this->for_people,
            DocumentTypes::COUNTERPARTIES => $this->for_counterparties,
            DocumentTypes::COMPANIES => $this->for_companies,
            default => false,
        };
    }
}
