<?php

namespace App\Mcp\Tools;

use App\Enums\JournalType;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record-expense')]
#[Description('Record an expense paid from a money account into an expense category. Creates a draft unless post is true.')]
class RecordExpenseTool extends RecordCashflowTool
{
    protected function type(): JournalType
    {
        return JournalType::Expense;
    }
}
