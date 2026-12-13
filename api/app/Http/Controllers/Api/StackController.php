<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Customer;
use App\Models\Project;
use App\Services\Projects\Projects;
use App\Services\Stacks\StackRequest;
use App\Services\Stacks\Stacks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Stacks (docs/stacks.md): a stack file makes or changes the websites, the database servers and
 * the network of one project of one customer in one step. An administrator or a reseller selects
 * the customer. A website owner uses its own account. The service App\Services\Stacks\Stacks
 * checks the file and does the work.
 */
class StackController extends Controller
{
    public function __construct(private Stacks $stacks) {}

    /** What an apply would add, change and remove. Changes nothing. The errors of the file are in the answer. */
    public function preview(Request $request): JsonResponse
    {
        self::refuseLimited($request);
        $input = StackRequest::from($request);

        return response()->json($this->stacks->preview($request, self::customer($request, $input), $input)->toArray());
    }

    /** Makes and changes the members of the stack. Nothing is made when one check fails. */
    public function apply(Request $request): JsonResponse
    {
        self::refuseLimited($request);
        $input = StackRequest::from($request);
        ['project' => $project, 'plan' => $plan, 'jobs' => $jobs] = $this->stacks->apply($request, self::customer($request, $input), $input);

        return response()->json([
            'project' => Projects::present($project),
            'plan' => $plan->toArray(),
            'jobs' => JobResource::collection($jobs),
        ], $jobs ? 202 : 200);
    }

    /** The stored file of the stack of a project, with no values, and the state of each member. */
    public function show(Request $request, string $id): JsonResponse
    {
        self::refuseLimited($request);
        $ids = $request->user()->visibleCustomerIds();
        $project = Project::query()->when($ids !== null, fn ($q) => $q->whereIn('customer_id', $ids))->findOrFail($id);

        return response()->json(Stacks::state($request, $project));
    }

    /**
     * A member with a list of websites cannot see the projects. A stack would give its websites
     * the shared variables of the project, and make websites (EnsureWebsiteList).
     */
    private static function refuseLimited(Request $request): void
    {
        abort_if((bool) $request->user()->limited_websites, 403, 'Your access is limited to some websites of the account. Ask a manager of the account to apply a stack.');
    }

    /**
     * The customer of the stack: the customer of the request, or the customer of the user. An
     * administrator selects each customer, a reseller its own account and its customers, and an
     * owner only its own account.
     *
     * @throws ValidationException
     */
    private static function customer(Request $request, StackRequest $input): Customer
    {
        $user = $request->user();
        $customerId = $input->customerId ?? $user->customer_id;
        $customer = $customerId && $user->canSeeCustomer($customerId) ? Customer::with('plan')->find($customerId) : null;
        if (! $customer) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }

        return $customer;
    }
}
