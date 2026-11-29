<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expenses\StoreExpenseCategoryRequest;
use App\Http\Requests\Expenses\StoreExpenseRequest;
use App\Http\Resources\ExpenseCategoryResource;
use App\Http\Resources\ExpenseResource;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Services\Expenses\ExpenseService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ExpenseController extends Controller
{
    /** GET /api/v1/expense-categories */
    public function categories(Request $request): AnonymousResourceCollection
    {
        return ExpenseCategoryResource::collection(
            ExpenseCategory::query()
                ->where('branch_id', $request->user()->branch_id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
        );
    }

    /** POST /api/v1/expense-categories  Body: { name_ar, name_en?, sort_order? } (cash.manage) */
    public function storeCategory(StoreExpenseCategoryRequest $request): JsonResponse
    {
        $category = ExpenseCategory::create([
            'branch_id' => $request->user()->branch_id,
            'name_ar' => $request->validated('name_ar'),
            'name_en' => $request->validated('name_en'),
            'sort_order' => (int) ($request->validated('sort_order') ?? 0),
        ]);

        return ExpenseCategoryResource::make($category->fresh())->response()->setStatusCode(201);
    }

    /**
     * GET /api/v1/expenses?from=&to=&expense_category_id=&status=
     * المدير (cash.manage / reports.financial) يرى الكل، والكاشير يرى ما سجّله هو فقط.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user->canAny(['expenses.create', 'cash.manage', 'reports.financial']), 403);
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'expense_category_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:posted,voided'],
        ]);

        return ExpenseResource::collection(
            Expense::query()
                ->with(['category', 'method', 'creator'])
                ->where('branch_id', $user->branch_id)
                ->unless($user->canAny(['cash.manage', 'reports.financial']), fn ($q) => $q->where('created_by', $user->id))
                ->when($request->filled('from'), fn ($q) => $q->whereDate('expense_date', '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate('expense_date', '<=', $request->input('to')))
                ->when($request->filled('expense_category_id'), fn ($q) => $q->where('expense_category_id', $request->integer('expense_category_id')))
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
                ->orderByDesc('expense_date')
                ->orderByDesc('id')
                ->paginate(30)
        );
    }

    /**
     * POST /api/v1/expenses  (multipart/form-data عند إرفاق صورة)
     * Body: { uuid?, expense_category_id, amount, payment_method_id, expense_date?, description?, receipt_image? }
     */
    public function store(StoreExpenseRequest $request, ExpenseService $service): JsonResponse
    {
        $uuid = $request->validated('uuid');
        $alreadyExists = $uuid !== null && Expense::query()->where('uuid', $uuid)->exists();

        $expense = $service->create(
            $request->user(),
            $request->attributes->get('device'),
            ExpenseCategory::query()->findOrFail($request->integer('expense_category_id')),
            (string) $request->validated('amount'),
            PaymentMethod::query()->findOrFail($request->integer('payment_method_id')),
            $request->filled('expense_date') ? CarbonImmutable::parse($request->input('expense_date')) : null,
            $request->validated('description'),
            $request->file('receipt_image'),
            $uuid,
        );

        return ExpenseResource::make($expense->load(['category', 'method', 'creator']))
            ->response()
            ->setStatusCode($alreadyExists ? 200 : 201);
    }

    /** GET /api/v1/expenses/{id} */
    public function show(Request $request, Expense $expense): ExpenseResource
    {
        $user = $request->user();
        abort_unless($expense->branch_id === $user->branch_id, 404);
        abort_unless($expense->created_by === $user->id || $user->canAny(['cash.manage', 'reports.financial']), 403);

        return ExpenseResource::make($expense->load(['category', 'method', 'creator']));
    }

    /** POST /api/v1/expenses/{id}/void  Body: { reason } (cash.manage) */
    public function void(Request $request, Expense $expense, ExpenseService $service): ExpenseResource
    {
        abort_unless($request->user()->can('cash.manage'), 403);
        abort_unless($expense->branch_id === $request->user()->branch_id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        $expense = $service->void($request->user(), $request->attributes->get('device'), $expense, $data['reason']);

        return ExpenseResource::make($expense->load(['category', 'method', 'creator']));
    }
}
