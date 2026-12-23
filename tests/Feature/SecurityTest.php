<?php

/**
 * Phase 6 (task 6.7). Probes that go across the whole app: the Content-Security-Policy and its nonce,
 * hostile input on every list and filter, escaping of stored text, and fields a user must not be able
 * to set. Throttling, passcode gating and upload checks have their own tests (AuthenticationTest,
 * RepairPasscodeTest, VoidRefundTest, Phase3ReviewTest).
 */

use App\Models\Customer;
use App\Models\Organization;
use App\Models\RepairJob;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->s = scenario();
});

/** @return list<string> Every script tag in an HTML page. */
function scriptTags(string $html): array
{
    preg_match_all('/<script\b[^>]*>/i', $html, $m);

    return $m[0];
}

it('sends a Content-Security-Policy whose nonce is on every script tag', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id]);
    $pages = [route('login'), route('dashboard'), route('repairs.show', $job), route('repairs.print', [$job, 'service-order']), route('reports.print', ['daily-sales'])];

    foreach ($pages as $i => $url) {
        $response = $i === 0 ? $this->get($url) : $this->actingAs($this->s->superAdmin)->get($url);
        $policy = (string) $response->assertOk()->headers->get('Content-Security-Policy');
        expect($policy)->toContain("script-src 'self' 'nonce-")->toContain("object-src 'none'")->toContain("frame-ancestors 'self'");

        preg_match("/'nonce-([^']+)'/", $policy, $m);
        $html = (string) $response->getContent();
        foreach (scriptTags($html) as $tag) {
            $executable = ! str_contains($tag, 'application/json');
            if ($executable) {
                expect(str_contains($tag, 'nonce="'.$m[1].'"'))->toBeTrue("{$url}: {$tag} has no nonce");
            }
        }
        // Inline event handlers would be blocked, so there must be none.
        expect(preg_match('/\son(click|load|change|submit|error)=/i', $html))->toBe(0, "{$url} has an inline event handler");
    }

    // A fresh nonce every time.
    $a = $this->get(route('login'))->headers->get('Content-Security-Policy');
    $b = $this->get(route('login'))->headers->get('Content-Security-Policy');
    expect($a)->not->toBe($b);
});

it('survives hostile input on every list and filter without a server error', function () {
    $probes = ["' OR '1'='1", '1; DROP TABLE users; --', "%' UNION SELECT password FROM users --", '<script>alert(1)</script>', '../../../../etc/passwd', str_repeat('A', 5000), '0x7FFFFFFF', '-1'];
    $params = ['search', 'q', 'status', 'from', 'to', 'branch', 'type', 'category', 'method', 'staff', 'sort', 'direction', 'page', 'age', 'supplier'];
    $lists = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true)
        && $r->parameterNames() === [] && $r->getName() !== null && ! str_starts_with($r->uri(), '_') && $r->getName() !== 'logout'
        && collect($r->gatherMiddleware())->contains('auth'));
    expect($lists->count())->toBeGreaterThan(40);
    $users = DB::table('users')->count();

    $errors = [];
    foreach ($lists as $route) {
        foreach ($probes as $probe) {
            $query = array_fill_keys($params, $probe);
            $status = $this->actingAs($this->s->superAdmin)->get(route($route->getName()).'?'.http_build_query($query))->getStatusCode();
            if ($status >= 500) {
                $errors[] = "{$route->getName()} answered {$status} to ".substr($probe, 0, 30);
            }
        }
    }

    expect($errors)->toBe([])->and(DB::table('users')->count())->toBe($users);
});

it('escapes stored text on screens and printouts', function () {
    $evil = '<script>alert("x")</script><img src=x onerror=alert(1)>';
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id, 'full_name' => $evil]);
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $customer->id, 'reported_problem' => $evil, 'customer_snapshot' => ['full_name' => $evil]]);

    foreach ([route('customers.show', $customer), route('repairs.show', $job), route('repairs.print', [$job, 'service-order']), route('repairs.print', [$job, 'claim-stub'])] as $url) {
        $html = (string) $this->actingAs($this->s->superAdmin)->get($url)->assertOk()->getContent();
        expect(str_contains($html, '<script>alert("x")</script>') || str_contains($html, '<img src=x onerror'))->toBeFalse("{$url} prints the text unescaped");
    }
});

it('ignores fields a user must not set for themselves', function () {
    $other = Organization::factory()->create();

    // Profile: no moving to another organization, no activating oneself, no changing one's own role.
    $this->actingAs($this->s->cashierA)->patch(route('profile.update'), [
        'name' => 'Cashier A', 'email' => 'cashier.a@example.test', 'organization_id' => $other->id, 'is_active' => false, 'role' => 'Super Administrator',
    ]);
    $me = $this->s->cashierA->fresh();
    expect($me->organization_id)->toBe($this->s->organization->id)->and($me->is_active)->toBeTrue()->and($me->hasRole('Cashier'))->toBeTrue();

    // A customer cannot be moved to another organization through the form.
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id]);
    $this->actingAs($this->s->managerA)->put(route('customers.update', $customer), [
        'full_name' => 'Renamed', 'phone' => '09171234567', 'organization_id' => $other->id, 'customer_code' => 'HACKED',
    ]);
    expect($customer->fresh()->organization_id)->toBe($this->s->organization->id)->and($customer->fresh()->customer_code)->not->toBe('HACKED');
});
