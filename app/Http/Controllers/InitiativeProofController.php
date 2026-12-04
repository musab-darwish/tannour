<?php

namespace App\Http\Controllers;

use App\Models\InitiativeBreadExit;
use App\Services\InitiativeBreadService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InitiativeProofController extends Controller
{
    /** A delivery's photo, from private storage, guarded as the logo is (see BakeryLogoController). */
    public function __invoke(InitiativeBreadExit $exit): StreamedResponse
    {
        $disk = Storage::disk(InitiativeBreadService::PROOF_DISK);

        abort_if($exit->proof_path === null || ! $disk->exists($exit->proof_path), 404);

        return $disk->response($exit->proof_path, headers: [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
