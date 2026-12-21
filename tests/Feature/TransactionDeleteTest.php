<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Transaction $txn;

    protected function setUp(): void
    {
        parent::setUp();
        $business = Business::create(['name' => 'Delete Test', 'slug' => 'delete-test', 'trial_ends_at' => now()->addWeek()]);
        $this->owner = User::create([
            'business_id' => $business->id, 'name' => 'Owner', 'email' => 'delete-owner@example.test',
            'password' => 'password', 'role' => 'owner', 'is_active' => true, 'is_approved' => true,
        ]);
        $this->txn = Transaction::create([
            'business_id' => $business->id, 'created_by' => $this->owner->id, 'type' => 'expense',
            'title' => 'Fabric', 'amount' => 100, 'payment_method' => 'cash',
            'transaction_date' => now()->toDateString(),
        ]);
        $this->actingAs($this->owner);
    }

    public function test_expenses_list_uses_inline_confirm_not_native_confirm(): void
    {
        $this->get(route('accounts.expenses'))
            ->assertOk()
            ->assertSee('data-delete-confirm', false)
            ->assertDontSee("onsubmit=\"return confirm('Delete?')\"", false);
    }

    public function test_delete_requires_inline_confirmation(): void
    {
        $this->delete(route('accounts.transactions.destroy', $this->txn))
            ->assertSessionHasErrors('confirmed');
        $this->assertNotSoftDeleted($this->txn);
    }

    public function test_confirmed_delete_soft_deletes(): void
    {
        $this->delete(route('accounts.transactions.destroy', $this->txn), ['confirmed' => '1'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSoftDeleted($this->txn);
    }

    public function test_cannot_delete_another_business_transaction(): void
    {
        $other = Business::create(['name' => 'Other', 'slug' => 'other-delete', 'trial_ends_at' => now()->addWeek()]);
        $foreign = Transaction::create([
            'business_id' => $other->id, 'created_by' => $this->owner->id, 'type' => 'expense',
            'title' => 'Foreign', 'amount' => 50, 'payment_method' => 'cash',
            'transaction_date' => now()->toDateString(),
        ]);
        $this->delete(route('accounts.transactions.destroy', $foreign), ['confirmed' => '1'])
            ->assertForbidden();
        $this->assertNotSoftDeleted($foreign);
    }

    public function test_staff_cannot_delete(): void
    {
        $staff = User::create([
            'business_id' => $this->owner->business_id, 'name' => 'Staff', 'email' => 'delete-staff@example.test',
            'password' => 'password', 'role' => 'staff', 'is_active' => true, 'is_approved' => true,
        ]);
        $this->actingAs($staff)
            ->delete(route('accounts.transactions.destroy', $this->txn), ['confirmed' => '1'])
            ->assertForbidden();
        $this->assertNotSoftDeleted($this->txn);
    }
}
