<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountCategory;
use App\Models\Employee;
use App\Models\EmployeePayment;
use App\Models\EmployeeNotification;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BotAccountingController extends Controller
{
    public function categories(Request $request)
    {
        return response()->json(['data' => AccountCategory::where('business_id', $request->attributes->get('business_id'))
            ->orderBy('name')->get(['id', 'name', 'type'])]);
    }

    public function store(Request $request)
    {
        $businessId = $request->attributes->get('business_id');
        $data = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
            'category_id' => ['required', 'integer', Rule::exists('account_categories', 'id')->where('business_id', $businessId)->where('type', is_string($request->input('type')) ? $request->input('type') : '')],
            'title' => 'required|string|max:255',
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/D'],
            'transaction_date' => 'required|date_format:Y-m-d',
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bkash', 'nagad', 'rocket', 'bank', 'other'])],
            'notes' => 'nullable|string|max:1000',
        ]);
        // Simple settled income/expenses only; payroll, bills and stock purchases use their own modules.
        $transaction = Transaction::create($data + [
            'business_id' => $businessId, 'created_by' => $request->attributes->get('bot_actor_id'),
        ]);

        return response()->json(['id' => $transaction->id, 'type' => $transaction->type, 'amount' => $transaction->amount,
            'category_id' => $transaction->category_id, 'transaction_date' => $transaction->transaction_date->toDateString()], 201);
    }

    public function employees(Request $request)
    {
        $query = Employee::where('business_id', $request->attributes->get('business_id'));
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('name', 'like', '%'.$search.'%');
        }
        return response()->json(['data' => $query->orderBy('name')->limit(100)
            ->get(['id', 'name', 'designation', 'department', 'status'])]);
    }

    public function employeePayments(Request $request, int $id)
    {
        $businessId = $request->attributes->get('business_id');
        $employee = Employee::where('business_id', $businessId)->find($id);
        if (!$employee) return response()->json(['error' => ['code' => 'not_found', 'message' => 'Employee not found.']], 404);
        $query = EmployeePayment::where('business_id', $businessId)->where('employee_id', $id);
        if ($from = $request->query('from')) $query->whereDate('payment_date', '>=', $from);
        if ($to = $request->query('to')) $query->whereDate('payment_date', '<=', $to);
        return response()->json(['employee' => ['id' => $employee->id, 'name' => $employee->name],
            'data' => $query->orderBy('payment_date')->orderBy('id')->limit(500)
                ->get(['id', 'payment_date', 'amount', 'type', 'payment_method', 'notes', 'transaction_id'])]);
    }

    public function storeEmployeePayment(Request $request, int $id)
    {
        $businessId = $request->attributes->get('business_id');
        $employee = Employee::where('business_id', $businessId)->find($id);
        if (!$employee) return response()->json(['error' => ['code' => 'not_found', 'message' => 'Employee not found.']], 404);
        $data = $request->validate([
            'type' => ['required', Rule::in(['advance', 'salary', 'bonus'])],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/D'],
            'payment_date' => 'required|date_format:Y-m-d',
            'payment_method' => ['sometimes', Rule::in(['cash', 'card', 'bkash', 'nagad', 'rocket', 'bank', 'other'])],
            'notes' => 'nullable|string|max:1000',
        ]);
        $data['payment_method'] ??= 'cash';
        $actorId = $request->attributes->get('bot_actor_id');
        $payment = DB::transaction(function () use ($data, $employee, $businessId, $actorId) {
            $payCat = AccountCategory::firstOrCreate(
                ['business_id' => $businessId, 'name' => 'Salary & Wages', 'type' => 'expense']);
            $transaction = Transaction::create([
                'business_id' => $businessId, 'category_id' => $payCat->id, 'created_by' => $actorId,
                'type' => 'expense', 'title' => ucfirst($data['type']).' payment to '.$employee->name,
                'amount' => $data['amount'], 'payment_method' => $data['payment_method'],
                'reference' => 'EMPPAY-'.$employee->id, 'transaction_date' => $data['payment_date'],
            ]);
            $payment = EmployeePayment::create([
                'business_id' => $businessId, 'employee_id' => $employee->id, 'created_by' => $actorId,
                'transaction_id' => $transaction->id, 'payment_date' => $data['payment_date'],
                'amount' => $data['amount'], 'type' => $data['type'],
                'payment_method' => $data['payment_method'], 'notes' => $data['notes'] ?? null,
            ]);
            $typeLabels = ['advance' => 'অগ্রিম', 'salary' => 'বেতন', 'bonus' => 'বোনাস'];
            EmployeeNotification::notify($businessId, $employee->id, 'payment',
                ($typeLabels[$data['type']] ?? 'পেমেন্ট').' ৳'.number_format((float) $data['amount']),
                Carbon::parse($data['payment_date'])->format('d M Y').' তারিখে '.($typeLabels[$data['type']] ?? 'পেমেন্ট').' হিসেবে ৳'.number_format((float) $data['amount']).' record হয়েছে',
                route('production.worker.dashboard'));
            return $payment;
        });
        return response()->json(['id' => $payment->id, 'employee_id' => $employee->id, 'employee_name' => $employee->name,
            'type' => $payment->type, 'amount' => $payment->amount,
            'payment_date' => $payment->payment_date->toDateString(), 'transaction_id' => $payment->transaction_id], 201);
    }

    public function configuration(Request $request)
    {
        $record = $request->attributes->get('bot_automation');

        return response()->json(['business_id' => $record->business_id, 'settings' => $record->settings ?? [],
            'credentials' => $record->secrets ?? []])->header('Cache-Control', 'no-store, private');
    }
}
