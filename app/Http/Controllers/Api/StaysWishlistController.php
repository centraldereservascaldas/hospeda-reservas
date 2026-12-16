<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaysWishlistReader;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class StaysWishlistController extends Controller
{
    public function show(string $short, StaysWishlistReader $wishlistReader): JsonResponse
    {
        try {
            $propertyIds = $wishlistReader->getApartmentIds($short);
        } catch (RuntimeException) {
            return response()->json([
                'success' => false,
                'message' => 'Não foi possível consultar esta lista da Stays agora.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        abort_if($propertyIds === [], 404);

        return response()->json([
            'data' => [
                'property_ids' => $propertyIds,
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
