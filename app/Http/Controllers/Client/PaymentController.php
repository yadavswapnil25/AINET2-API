<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function eventValidationHandle(Request $request): JsonResponse
    {
        $email = (string) $request->input('email', '');
        $normalizedEmail = strtolower(trim($email));

        if ($normalizedEmail === '') {
            return response()->json([
                'status' => true,
                'message' => 'Validation passed. You can register.',
            ]);
        }

        // Find the user by email (case-insensitive, including soft deleted records)
        $user = User::withTrashed()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->first();

        if (!$user) {
            // If the user is not found, return a success message
            return response()->json([
                'status' => true,
                'message' => 'Validation passed. You can register.',
            ]);
        }

        // If the user is found, return a failure message
        return response()->json([
            'status' => false,
            'message' => 'You have already registered.',
        ]);
    }
}
