<?php

namespace Tests\Feature\Holding;

use App\Models\Entity;
use App\Models\Person;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The database itself refuses invalid shareholdings (defence in depth behind
 * SaveOwnership). Postgres only — SQLite cannot add CHECKs after the fact.
 */
class DatabaseConstraintsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('CHECK constraints are created on PostgreSQL only.');
        }
    }

    /** @return array<string, array{0: callable(Entity, Entity, Person): array<string, mixed>}> */
    public static function invalidRows(): array
    {
        return [
            'two owners' => [fn ($e, $o, $p) => ['owner_entity_id' => $o->id, 'owner_person_id' => $p->id]],
            'no owner' => [fn ($e, $o, $p) => []],
            'owns itself' => [fn ($e, $o, $p) => ['owner_entity_id' => $e->id]],
            'over 100%' => [fn ($e, $o, $p) => ['owner_person_id' => $p->id, 'percentage' => 101]],
            'ends before it starts' => [fn ($e, $o, $p) => ['owner_person_id' => $p->id, 'effective_to' => '2023-01-01']],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_rejected(callable $row): void
    {
        [$entity, $other] = Entity::factory()->count(2)->create();
        $person = Person::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('entity_ownerships')->insert(array_merge([
            'entity_id' => $entity->id, 'percentage' => 10, 'effective_from' => '2024-01-01',
        ], $row($entity, $other, $person)));
    }
}
