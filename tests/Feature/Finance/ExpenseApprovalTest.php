<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\JournalEntry;
use App\Notifications\ExpenseAwaitingApproval;
use Illuminate\Support\Facades\Notification;

class ExpenseApprovalTest extends LedgerTestCase
{
    public function test_expenses_above_the_limit_need_a_second_approver(): void
    {
        Notification::fake();
        $entity = $this->entity();
        $entity->update(['expense_approval_threshold' => '1000']);
        $bank = $this->moneyAccount($entity);
        $owner = $this->owner();
        $finance = $this->userWithRole(SystemRole::Finance); // has finance.approve
        $payload = fn (string $amount) => [
            'entity_id' => $entity->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($entity, '6400')->id, 'amount' => $amount, 'description' => 'Laptop', 'post' => true,
        ];

        // Below the limit: posted at once.
        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $payload('999'))->assertSessionHasNoErrors();
        $this->assertTrue(JournalEntry::query()->sole()->isPosted());

        // Above: stays a draft, the other approvers are told.
        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $payload('1500'))->assertSessionHasNoErrors();
        $draft = JournalEntry::query()->latest('id')->first();
        $this->assertFalse($draft->isPosted());
        Notification::assertSentTo($owner, ExpenseAwaitingApproval::class);
        Notification::assertNotSentTo($finance, ExpenseAwaitingApproval::class);

        // The author cannot post it; someone else with approval rights can.
        $this->actingAs($finance)->get(route('finance.transactions.show', $draft))->assertInertia(fn ($p) => $p->where('needsApproval', true)->where('can.post', false));
        $this->actingAs($finance)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('post');
        $this->actingAs($owner)->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->fresh()->isPosted());
    }
}
