<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;

class PaymentsController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct() {

    }

    /**
     * @OA\Get(
     *   tags={"Payments"},
     *   path="/payments",
     *   summary="Get all payments",
     *   security={{"bearerAuth":{}}},
     *   @OA\Response(response=200, description="OK"),
     *   @OA\Response(response=403, description="Forbidden"),
     * )
     */
    public function getPayments() {
        // Every row holds a member's email and date of birth. Returned by hand: this app's
        // exception handler turns abort(403) into a 500.
        if (!Gate::allows('athletes:admin')) {
            return response()->json(['error' => 'forbidden', 'message' => 'You do not have permission to see payments.'], 403);
        }

        $payments = Payment::query()->get()->all();
        return response()->json($payments);
    }

    public function getPayment($id) {
        $payment = Payment::query()->find($id);
        return response()->json($payment);
    }

    public function deletePayment($id) {
        $payment = Payment::query()->find($id);
        return response()->json($payment);
    }
}
