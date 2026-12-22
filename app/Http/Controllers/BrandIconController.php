<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Support\BrandIcon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The favicon and home-screen icons, public because the sign-in page needs them before anyone has
 * signed in. They are the business's own logo made square. With no logo, the built-in icon answers.
 */
class BrandIconController extends Controller
{
    public function show(int $size): StreamedResponse
    {
        abort_unless(in_array($size, BrandIcon::SIZES, true), 404);

        // This system runs one business, as the sign-in screen already assumes.
        $organization = Organization::query()->withoutGlobalScopes()->orderBy('id')->first();
        $path = $organization instanceof Organization ? BrandIcon::path($organization, $size) : null;
        abort_if($path === null, 404);

        return Storage::disk('public')->response($path, null, [
            'Content-Type' => 'image/png',
            // The link carries ?v= from the logo, so a long cache is safe.
            'Cache-Control' => 'public, max-age=2592000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
