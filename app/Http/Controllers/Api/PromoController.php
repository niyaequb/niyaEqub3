<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\BannerResource;
use Illuminate\Http\Request;

class PromoController extends Controller
{
    //

    public function index()
    {
        $banners = \App\Models\Banner::where('is_active', true)->get();

        return response()->json([
            // Seconds each banner stays on screen. Set from the admin panel
            // (Banners -> Slide duration); the apps fall back to 5 if absent.
            'banner_slide_duration' => \App\Models\Banner::slideDuration(),
            'banners' => BannerResource::collection($banners),
            // Company facts were removed from the app (Dec 2026). The key
            // stays, always empty, so app builds already installed keep
            // parsing this response and simply show nothing.
            'company_facts' => [],
        ]);
    }
}
