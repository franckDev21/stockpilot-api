<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(): JsonResponse
    {
        // withTrashed : sans les tombstones, une suppression faite sur un poste
        // resterait invisible pour l'autre, qui garderait la ligne indéfiniment.
        return response()->json(Customer::withTrashed()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'whatsapp' => 'nullable|string',
            'address' => 'nullable|string',
            'type' => 'sometimes|in:wholesale,retail',
            'notes' => 'nullable|string',
        ]);

        return response()->json(Customer::create($data), 201);
    }

    public function show(Customer $customer): JsonResponse
    {
        return response()->json($customer);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string',
            'email' => 'nullable|email',
            'whatsapp' => 'nullable|string',
            'address' => 'nullable|string',
            'type' => 'sometimes|in:wholesale,retail',
            'notes' => 'nullable|string',
        ]);

        $customer->update($data);

        return response()->json($customer);
    }

    public function destroy(Customer $customer): JsonResponse
    {
        $customer->delete();

        return response()->json(['success' => true]);
    }

    public function balance(Customer $customer): JsonResponse
    {
        // Calculé depuis les ventes non soldées (si module Ventes réactivé)
        return response()->json(['customer_id' => $customer->id, 'balance' => 0]);
    }
}
