<?php

namespace App\Http\Controllers;

use App\Booking\HoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ShowController extends Controller
{
    public function __construct(private HoldService $holds) {}

    public function layout(int $show): JsonResponse
    {
        return response()->json($this->holds->layout($show))->header('Cache-Control', 'public, max-age=60');
    }

    /** The map is the same for everyone, so all viewers share one read per second.
     *  It may be slightly stale; hold() always checks the real rows. */
    public function availability(int $show): JsonResponse
    {
        $seats = Cache::remember("availability:$show", 1, fn () => $this->holds->availability($show));

        return response()->json(['seats' => $seats])->header('Cache-Control', 'public, max-age=1');
    }

    public function mine(Request $request, int $show): array
    {
        return $this->holds->mine($request->attributes->get('userId'), $show);
    }
}
