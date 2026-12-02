<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\PlatformScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PlatformCapabilitiesController
{
    public function show(Request $request): JsonResponse
    {
        $id = (int) $request->user('api')->id;

        return response()->json(['data' => [
            'scopes' => PlatformScopes::keys($id),
            'restricted' => PlatformScopes::restricted($id),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
