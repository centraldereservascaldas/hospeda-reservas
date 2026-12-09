<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSharedWishlistRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SharedWishlistController extends Controller
{
    public function store(StoreSharedWishlistRequest $request): JsonResponse
    {
        $token = bin2hex(random_bytes(32));
        DB::table('shared_wishlists')->insert([
            'token' => $token,
            'property_ids' => json_encode($request->validated('property_ids'), JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return response()->json(['data' => ['token' => $token]], 201)->header('Cache-Control', 'no-store');
    }

    public function show(string $token): JsonResponse
    {
        $list = DB::table('shared_wishlists')->where('token', $token)->first();
        abort_if($list === null, 404);

        return response()->json(['data' => ['property_ids' => json_decode($list->property_ids, true, 512, JSON_THROW_ON_ERROR)]])
            ->header('Cache-Control', 'no-store');
    }
}
