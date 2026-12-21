<?php
namespace Tests\Feature;
use App\Models\AccountCategory;
use App\Models\ActivityLog;
use App\Models\Business;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class TransactionEditTest extends TestCase
{
    use RefreshDatabase;
    private User $owner; private Transaction $txn; private AccountCategory $cat;
    protected function setUp(): void
    {
        parent::setUp();
        $b = Business::create(['name'=>'Edit Test','slug'=>'edit-test','trial_ends_at'=>now()->addWeek()]);
        $this->owner = User::create(['business_id'=>$b->id,'name'=>'Owner','email'=>'edit-owner@example.test','password'=>'password','role'=>'owner','is_active'=>true,'is_approved'=>true]);
        $this->cat = AccountCategory::create(['business_id'=>$b->id,'name'=>'Fabric','type'=>'expense']);
        $this->txn = Transaction::create(['business_id'=>$b->id,'category_id'=>$this->cat->id,'created_by'=>$this->owner->id,'type'=>'expense','title'=>'Old','amount'=>100,'payment_method'=>'cash','reference'=>'MAT-9','transaction_date'=>'2026-07-01']);
        $this->actingAs($this->owner);
    }
    public function test_report_row_opens_same_page_edit_modal_and_direct_form_still_warns_linked(): void
    {
        $this->get(route('reports.expense-category',['from'=>'2026-07-01','to'=>'2026-07-31']))
            ->assertOk()
            ->assertSee('data-expense-edit-id="'.$this->txn->id.'"', false)
            ->assertSee('onclick="openExpenseEdit('.$this->txn->id.', this)"', false)
            ->assertSee('id="expenseEditModal"', false)
            ->assertSee('id="expenseEditForm"', false)
            ->assertSee('material purchase')
            ->assertDontSee(route('accounts.transactions.edit',['transaction'=>$this->txn->id,'return_to'=>'/reports/expense-category?from=2026-07-01&to=2026-07-31']), false);
        $this->get(route('accounts.expenses'))
            ->assertOk()->assertSee('id="expenseEditModal"', false)
            ->assertSee('data-expense-edit-id="'.$this->txn->id.'"', false);
        $this->get(route('accounts.transactions.edit',['transaction'=>$this->txn->id,'return_to'=>'/reports/expense-category?from=2026-07-01&to=2026-07-31']))
            ->assertOk()->assertSee('Linked record warning')->assertSee('material purchase')->assertSee('name="reference"', false);
    }
    public function test_update_all_fields_audits_and_returns_to_report(): void
    {
        $cat2 = AccountCategory::create(['business_id'=>$this->owner->business_id,'name'=>'Transport','type'=>'expense']);
        $this->put(route('accounts.transactions.update',$this->txn),[
            'title'=>'New','category_id'=>$cat2->id,'amount'=>125.50,'transaction_date'=>'2026-07-02',
            'payment_method'=>'bkash','reference'=>'REF-1','notes'=>'note',
            'return_to'=>'/reports/expense-category?from=2026-07-01&to=2026-07-31',
        ])->assertRedirect('/reports/expense-category?from=2026-07-01&to=2026-07-31');
        $this->assertDatabaseHas('transactions',['id'=>$this->txn->id,'title'=>'New','category_id'=>$cat2->id,'amount'=>125.50,'payment_method'=>'bkash','reference'=>'REF-1']);
        $log = ActivityLog::where('action','updated')->where('model_id',$this->txn->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('Old', $log->old_values['title']);
        $this->assertSame('New', $log->new_values['title']);
    }
    public function test_ajax_update_returns_json_and_validation_errors(): void
    {
        $this->putJson(route('accounts.transactions.update',$this->txn),[
            'title'=>'Ajax New','category_id'=>$this->cat->id,'amount'=>110,'transaction_date'=>'2026-07-03',
            'payment_method'=>'cash','reference'=>'MAT-9','notes'=>'ajax',
        ])->assertOk()->assertJsonPath('message','Expense updated.')
          ->assertJsonPath('transaction.id',$this->txn->id);
        $this->assertDatabaseHas('transactions',['id'=>$this->txn->id,'title'=>'Ajax New','amount'=>110]);

        $this->putJson(route('accounts.transactions.update',$this->txn),[
            'title'=>'','category_id'=>999999,'amount'=>0,'transaction_date'=>'bad','payment_method'=>'cash',
        ])->assertUnprocessable()->assertJsonValidationErrors(['title','category_id','amount','transaction_date']);
    }

    public function test_validation_and_scope(): void
    {
        $incomeCat = AccountCategory::create(['business_id'=>$this->owner->business_id,'name'=>'Sales','type'=>'income']);
        $this->put(route('accounts.transactions.update',$this->txn),[
            'title'=>'X','category_id'=>$incomeCat->id,'amount'=>0,'transaction_date'=>'bad','payment_method'=>'cash',
        ])->assertSessionHasErrors(['category_id','amount','transaction_date']);
        $staff = User::create(['business_id'=>$this->owner->business_id,'name'=>'Staff','email'=>'edit-staff@example.test','password'=>'password','role'=>'staff','is_active'=>true,'is_approved'=>true]);
        $this->actingAs($staff)->get(route('accounts.transactions.edit',$this->txn))->assertForbidden();
    }
}
