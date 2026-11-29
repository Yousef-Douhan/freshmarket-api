<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\StoreCustomerRequest;
use App\Http\Requests\Customers\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\LedgerEntryResource;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use App\Services\Customers\CustomerStatementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CustomerController extends Controller
{
    /** GET /api/v1/customers?search=&with_debt=1&per_page= (العميل النقدي لا يظهر) */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'with_debt' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $customers = Customer::query()
            ->where('branch_id', $request->user()->branch_id)
            ->where('is_walk_in', false)
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->trim()->toString();
                $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"));
            })
            ->when($request->boolean('with_debt'), fn ($q) => $q->withDebt()->orderByDesc('balance'))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 50));

        return CustomerResource::collection($customers)->additional([
            'meta' => ['total_debt' => Customer::query()
                ->where('branch_id', $request->user()->branch_id)
                ->withDebt()
                ->sum('balance')],
        ]);
    }

    /** POST /api/v1/customers */
    public function store(StoreCustomerRequest $request, CustomerService $service): JsonResponse
    {
        $customer = $service->create($request->user(), $request->validated(), $request->attributes->get('device'));

        return CustomerResource::make($customer)->response()->setStatusCode(201);
    }

    /** GET /api/v1/customers/{customer} */
    public function show(Request $request, Customer $customer): CustomerResource
    {
        $this->ensureSameBranch($request, $customer);

        return CustomerResource::make($customer);
    }

    /** PATCH /api/v1/customers/{customer} */
    public function update(UpdateCustomerRequest $request, Customer $customer, CustomerService $service): CustomerResource
    {
        $this->ensureSameBranch($request, $customer);

        return CustomerResource::make($service->update($customer, $request->validated()));
    }

    /** GET /api/v1/customers/{customer}/statement?from=2026-11-01&to=2026-11-30 */
    public function statement(Request $request, Customer $customer, CustomerStatementService $service): JsonResponse
    {
        $this->ensureSameBranch($request, $customer);
        abort_if($customer->is_walk_in, 404);

        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $timezone = $request->user()->branch?->timezone ?? 'Asia/Hebron';
        $statement = $service->build($customer, $request->input('from'), $request->input('to'), $timezone);

        return response()->json([
            'data' => [
                'customer' => CustomerResource::make($customer),
                'from' => $statement['from']->toDateString(),
                'to' => $statement['to']->toDateString(),
                'opening_balance' => $statement['opening_balance'],
                'total_debit' => $statement['total_debit'],
                'total_credit' => $statement['total_credit'],
                'closing_balance' => $statement['closing_balance'],
                'entries' => LedgerEntryResource::collection($statement['entries']),
            ],
        ]);
    }

    private function ensureSameBranch(Request $request, Customer $customer): void
    {
        abort_if($customer->branch_id !== $request->user()->branch_id, 404);
    }
}
