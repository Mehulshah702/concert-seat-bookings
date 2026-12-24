<?php

namespace App\Http\Controllers;

use App\Booking\BookingException;
use App\Booking\HoldService;
use App\Booking\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HoldController extends Controller
{
    public function __construct(private HoldService $holds, private PaymentService $payments) {}

    public function store(Request $request, int $show): JsonResponse
    {
        $data = $request->validate([
            'seatIds' => 'required|array|list|max:50',
            'seatIds.*' => 'integer|min:1|max:2147483647|distinct',
        ]);

        return response()->json($this->holds->hold($this->user($request), $show, array_map(intval(...), $data['seatIds'])), 201);
    }

    public function show(Request $request, string $hold): array
    {
        return $this->holds->get($this->user($request), $hold);
    }

    public function destroy(Request $request, string $hold): array
    {
        return $this->holds->release($this->user($request), $hold);
    }

    public function pay(Request $request, string $hold): JsonResponse
    {
        $request->merge(['idempotencyKey' => $request->header('Idempotency-Key')]);
        $data = $request->validate([
            'idempotencyKey' => 'required|string|max:100',
            'token' => 'required|in:tok_ok,tok_decline,tok_timeout',
        ]);
        [$status, $view] = $this->payments->pay($this->user($request), $hold, $data['idempotencyKey'], $data['token']);

        return match ($status) {
            'SUCCEEDED' => response()->json($view),
            'PENDING' => response()->json($view, 202),
            default => throw new BookingException(402, 'PAYMENT_DECLINED', 'Your payment did not go through. You have not been charged.', ['hold' => $view]),
        };
    }

    private function user(Request $request): string
    {
        return $request->attributes->get('userId');
    }
}
