<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Support\BatchRunner;
use App\Support\ItemValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Bulk import from documents: a list of items, each saved on its own and
 * reported back (ok + what was created, or the reason it failed).
 *  - dry_run: check everything, save nothing;
 *  - atomic:  all items or none.
 */
abstract class BatchTool extends OnseTool
{
    protected const MAX_ITEMS = 200;

    /**
     * Save one item; return what to report (e.g. ['id' => …]).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    abstract protected function item(array $item, User $user, Request $request): array;

    /** @return array<string, Type> JSON schema of one item */
    abstract protected function itemSchema(JsonSchema $schema): array;

    /** @return array<string, Type> extra top-level arguments */
    protected function extraSchema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Validate one item with Laravel rules; failures become field errors.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function validate(array $item, array $rules): array
    {
        return ItemValidator::validate($item, $rules);
    }

    protected function run(Request $request, User $user): Response
    {
        $items = $request->get('items');
        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            return Response::error(__('Pass items as a non-empty list.'));
        }
        if (count($items) > static::MAX_ITEMS) {
            return Response::error(__('At most :n items per call: split the document.', ['n' => static::MAX_ITEMS]));
        }

        return $this->json(BatchRunner::run(
            $items,
            fn (array $item) => $this->item($item, $user, $request),
            (bool) $request->get('dry_run', false),
            (bool) $request->get('atomic', false),
        ));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->extraSchema($schema),
            'items' => $schema->array()->items($schema->object($this->itemSchema($schema)))->description('Up to '.static::MAX_ITEMS.' items.')->required(),
            'dry_run' => $schema->boolean()->description('Check every item and report problems without saving anything. Use it first on a new document.'),
            'atomic' => $schema->boolean()->description('Save all items or none (default: save the valid ones).'),
        ];
    }
}
