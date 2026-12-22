<?php

use App\Support\BrandIcon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('public');
    $this->s = scenario();
    $this->org = $this->s->organization;

    /** A PNG of the given size with a transparent background and one opaque colored block. */
    $this->picture = function (int $width, int $height, array $block, array $rgb = [200, 30, 30]): string {
        $img = imagecreatetruecolor($width, $height);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, $block[0], $block[1], $block[2], $block[3], imagecolorallocate($img, ...$rgb));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    };
    $this->useLogo = function (string $png, string $column = 'logo_path') {
        $path = ($column === 'logo_path' ? 'logos/' : 'icons/').Str::random(20).'.png';
        Storage::disk('public')->put($path, $png);
        $this->org->forceFill([$column => $path])->save();

        return $path;
    };
    $this->pixel = function (string $binary, int $x, int $y): array {
        $img = imagecreatefromstring($binary);
        $c = imagecolorat($img, $x, $y);

        return ['a' => ($c >> 24) & 0x7F, 'r' => ($c >> 16) & 0xFF, 'g' => ($c >> 8) & 0xFF, 'b' => $c & 0xFF];
    };
});

it('has no icon to serve until a logo or icon is uploaded, and the page keeps the built-in one', function () {
    $this->get(route('brand.icon', 32))->assertNotFound();

    $html = $this->get(route('login'))->getContent();
    expect($html)->toContain('href="/favicon.ico"')->toContain('href="/favicon.svg"')->not->toContain('/brand/icon/');
});

it('serves the logo as square icons in every size, cached for a long time', function (int $size) {
    ($this->useLogo)(($this->picture)(800, 200, [0, 0, 799, 199]));

    $response = $this->get(route('brand.icon', $size))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=2592000')->toContain('immutable');
    [$w, $h] = getimagesizefromstring($response->streamedContent());
    expect([$w, $h])->toBe([$size, $size]);
})->with(BrandIcon::SIZES);

it('refuses sizes it does not make', function () {
    ($this->useLogo)(($this->picture)(100, 100, [0, 0, 99, 99]));

    foreach ([16, 64, 1000] as $size) {
        $this->get('/brand/icon/'.$size)->assertNotFound();
    }
    $this->get('/brand/icon/abc')->assertNotFound();
});

it('fits a wide logo inside the square without stretching it, on a transparent background', function () {
    ($this->useLogo)(($this->picture)(800, 200, [0, 0, 799, 199]));

    $binary = $this->get(route('brand.icon', 180))->streamedContent();

    // The logo is four times wider than tall: it fills the width (with a margin) and a quarter of the height.
    expect(($this->pixel)($binary, 90, 90)['a'])->toBe(0)->and(($this->pixel)($binary, 90, 90)['r'])->toBe(200)
        ->and(($this->pixel)($binary, 90, 10)['a'])->toBe(127)
        ->and(($this->pixel)($binary, 90, 170)['a'])->toBe(127)
        ->and(($this->pixel)($binary, 20, 90)['a'])->toBe(0)
        ->and(($this->pixel)($binary, 3, 90)['a'])->toBe(127);
});

it('trims the empty frame around a logo so the mark fills the icon', function () {
    // A 600 x 600 canvas with a small block in the middle. Untrimmed, the block would be a tiny dot.
    ($this->useLogo)(($this->picture)(600, 600, [250, 250, 349, 349]));

    $binary = $this->get(route('brand.icon', 192))->streamedContent();

    expect(($this->pixel)($binary, 20, 96)['a'])->toBe(0)->and(($this->pixel)($binary, 172, 96)['a'])->toBe(0)->and(($this->pixel)($binary, 4, 96)['a'])->toBe(127);
});

it('prefers the dedicated icon over the logo', function () {
    ($this->useLogo)(($this->picture)(300, 300, [0, 0, 299, 299], [200, 30, 30]));
    ($this->useLogo)(($this->picture)(300, 300, [0, 0, 299, 299], [20, 20, 220]), 'icon_path');

    $binary = $this->get(route('brand.icon', 180))->streamedContent();

    expect(($this->pixel)($binary, 90, 90))->toMatchArray(['r' => 20, 'b' => 220]);
});

it('links the page shell to the icons, with a version that changes with the picture', function () {
    ($this->useLogo)(($this->picture)(300, 300, [0, 0, 299, 299]));
    $first = BrandIcon::version($this->org->fresh());

    $html = $this->get(route('login'))->getContent();
    expect($html)->toContain('href="/brand/icon/32?v='.$first.'"')->toContain('href="/brand/icon/192?v='.$first.'"')->toContain('rel="apple-touch-icon" href="/brand/icon/180?v='.$first.'"')
        ->not->toContain('/favicon.ico');

    ($this->useLogo)(($this->picture)(300, 300, [0, 0, 299, 299], [1, 2, 3]));
    expect(BrandIcon::version($this->org->fresh()))->not->toBe($first);

    // Signed-in pages use the same icons.
    $this->actingAs($this->s->owner)->get(route('dashboard'))->assertOk();
    expect($this->get(route('dashboard'))->getContent())->toContain('/brand/icon/32?v='.BrandIcon::version($this->org->fresh()));
});

it('falls back to the built-in icon when the picture cannot be read', function () {
    $path = 'logos/broken.png';
    Storage::disk('public')->put($path, 'this is not an image');
    $this->org->forceFill(['logo_path' => $path])->save();

    $this->get(route('brand.icon', 32))->assertNotFound();
});

// Uploading it in Settings ------------------------------------------------

$payload = fn (array $o = []) => [
    'name' => 'Phone Doctor PH', 'currency' => 'PHP', 'timezone' => 'Asia/Manila', 'registration_info' => ['tin' => '1'], ...$o,
];

it('stores an uploaded icon re-encoded, shows it in settings and uses it for the favicon', function () use ($payload) {
    $this->actingAs($this->s->owner)->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->image('icon.jpg', 400, 400)]))->assertSessionHasNoErrors();

    $path = $this->org->fresh()->icon_path;
    expect($path)->toStartWith('icons/')->toEndWith('.png');
    Storage::disk('public')->assertExists($path);
    $this->get(route('admin.settings.edit', 'business'))->assertInertia(fn (Assert $page) => $page->where('values.icon_url', Storage::disk('public')->url($path)));
    $this->get(route('brand.icon', 32))->assertOk();
});

it('replaces and removes the icon, deleting what it made', function () use ($payload) {
    $this->actingAs($this->s->owner);
    $this->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->image('a.png', 300, 300)]));
    $first = $this->org->fresh()->icon_path;
    $this->get(route('brand.icon', 32))->assertOk();
    $firstIcon = 'brand/icons/'.md5($first).'-32.png';
    Storage::disk('public')->assertExists($firstIcon);

    $this->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->image('b.png', 300, 300)]));
    $second = $this->org->fresh()->icon_path;
    expect($second)->not->toBe($first);
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertMissing($firstIcon);

    $this->post(route('admin.settings.update', 'business'), $payload(['remove_icon' => true]))->assertSessionHasNoErrors();
    expect($this->org->fresh()->icon_path)->toBeNull();
    Storage::disk('public')->assertMissing($second);
    $this->get(route('brand.icon', 32))->assertNotFound();
});

it('removing the logo also removes the icons made from it', function () use ($payload) {
    $this->actingAs($this->s->owner);
    $this->post(route('admin.settings.update', 'business'), $payload(['logo' => UploadedFile::fake()->image('logo.png', 500, 200)]));
    $logo = $this->org->fresh()->logo_path;
    $this->get(route('brand.icon', 180))->assertOk();
    Storage::disk('public')->assertExists('brand/icons/'.md5($logo).'-180.png');

    $this->post(route('admin.settings.update', 'business'), $payload(['remove_logo' => true]));

    Storage::disk('public')->assertMissing('brand/icons/'.md5($logo).'-180.png');
    $this->get(route('brand.icon', 180))->assertNotFound();
});

it('rejects an icon that is too small, not a picture, or from someone who cannot manage settings', function () use ($payload) {
    $this->actingAs($this->s->owner);
    $this->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->image('tiny.png', 64, 64)]))->assertSessionHasErrors('icon');
    $this->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->create('icon.php', 10, 'application/x-php')]))->assertSessionHasErrors('icon');
    $this->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->create('big.png', 4000, 'image/png')]))->assertSessionHasErrors('icon');
    expect($this->org->fresh()->icon_path)->toBeNull();

    $this->actingAs($this->s->managerA)->post(route('admin.settings.update', 'business'), $payload(['icon' => UploadedFile::fake()->image('a.png', 300, 300)]))->assertForbidden();
});

it('shows the new sign-in page to anyone, with the business name and logo', function () {
    ($this->useLogo)(($this->picture)(300, 300, [0, 0, 299, 299]));

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/Login')->where('branding.name', $this->org->name)->where('branding.logo_url', fn ($url) => str_contains((string) $url, 'logos/')));
});
