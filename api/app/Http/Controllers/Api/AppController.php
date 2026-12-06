<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Apps\Apps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The catalogue of the apps of the app packs (docs/packs.md#the-app-contract-cf-app1): the apps
 * that a customer can install in a new website, with the runtimes and the database engines
 * that the panel has, and the plan limit of the customer.
 */
class AppController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['customerId' => ['sometimes', 'nullable', 'string']]);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        if (isset($data['customerId']) && ! $user->canSeeCustomer($data['customerId'])) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        // An administrator with no customer sees no plan values.
        $customer = $customerId ? Customer::with('plan')->find($customerId) : null;
        if ($customerId && $customer === null) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $usage = $customer ? Apps::usage($customer) : ['appsLimit' => null, 'appsUsed' => null];

        return response()->json(['data' => Apps::catalogue(), 'meta' => $usage]);
    }
}
