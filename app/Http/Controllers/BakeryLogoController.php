<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BakeryLogoController extends Controller
{
    /**
     * Serve the logo from private storage. Only PNG and JPEG are ever
     * accepted on upload, and `nosniff` stops a browser from reading
     * the file as anything other than the image type it was sent as.
     */
    public function __invoke(SettingsService $settings): StreamedResponse
    {
        $path = $settings->get(SettingKey::BakeryLogo);

        abort_if($path === '' || ! Storage::disk(SettingsService::LOGO_DISK)->exists($path), 404);

        return Storage::disk(SettingsService::LOGO_DISK)->response($path, headers: [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
