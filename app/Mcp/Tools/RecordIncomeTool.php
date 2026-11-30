<?php

namespace App\Mcp\Tools;

use App\Enums\JournalType;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('record-income')]
#[Description('Record income received into a money account from a revenue category. Creates a draft unless post is true.')]
class RecordIncomeTool extends RecordCashflowTool
{
    protected function type(): JournalType
    {
        return JournalType::Income;
    }
}
