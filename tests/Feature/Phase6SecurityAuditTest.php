<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_expected_public_routes_are_missing_authentication_and_throttles_are_attached(): void
    {
        $expectedPublicRoutes = [
            'GET api/health',
            'POST api/internal/purge-expired-data',
            'GET api/skills',
            'GET api/zones',
            'GET api/verify/certificates/{code}',
            'POST api/register',
            'POST api/register/check-email',
            'POST api/login',
            'POST api/auth/google',
            'POST api/forgot-password',
            'POST api/reset-password',
            'POST api/admin/login',
        ];

        $expectedThrottle = [
            'GET api/health' => [],
            'POST api/internal/purge-expired-data' => ['throttle:internal-cron'],
            'GET api/skills' => ['throttle:api'],
            'GET api/zones' => ['throttle:api'],
            'GET api/verify/certificates/{code}' => ['throttle:api'],
            'POST api/register' => ['throttle:register'],
            'POST api/register/check-email' => ['throttle:check-email'],
            'POST api/login' => ['throttle:login'],
            'POST api/auth/google' => ['throttle:login'],
            'POST api/forgot-password' => ['throttle:forgot-password'],
            'POST api/reset-password' => ['throttle:reset-password'],
            'POST api/admin/login' => ['throttle:login'],
            'POST api/me/email-verification/send' => ['throttle:api', 'throttle:email-verification-send'],
            'POST api/me/email-verification/verify' => ['throttle:api', 'throttle:email-verification-verify'],
            'POST api/guide/ask' => ['throttle:api', 'throttle:guide'],
            'POST api/operations/scan-paper' => ['throttle:api', 'throttle:10,1'],
            'POST api/operations/{id}/messages' => ['throttle:api', 'throttle:30,1'],
        ];

        $routesMissingAuth = [];

        foreach ($this->apiRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $routeMethods = $this->routeMethods($route);

            if (! in_array('auth:sanctum', $middleware, true)) {
                foreach ($routeMethods as $method) {
                    $routesMissingAuth[] = "{$method} {$route->uri()}";
                }
            }

            foreach ($routeMethods as $method) {
                $routeKey = "{$method} {$route->uri()}";
                $expected = array_key_exists($routeKey, $expectedThrottle)
                    ? $expectedThrottle[$routeKey]
                    : ['throttle:api'];

                $actualThrottle = array_values(array_filter(
                    $middleware,
                    static fn (string $item): bool => str_starts_with($item, 'throttle:'),
                ));

                $this->assertSame(
                    $expected,
                    $actualThrottle,
                    "Unexpected throttle middleware for [{$routeKey}].",
                );

                if (! in_array($routeKey, $expectedPublicRoutes, true)) {
                    $this->assertContains(
                        'auth:sanctum',
                        $middleware,
                        "Protected route [{$routeKey}] must require Sanctum authentication.",
                    );
                }
            }
        }

        $this->assertEqualsCanonicalizing($expectedPublicRoutes, $routesMissingAuth);
    }

    public function test_every_protected_api_route_returns_401_without_a_token(): void
    {
        $publicRoutes = [
            'GET api/health',
            'POST api/internal/purge-expired-data',
            'GET api/skills',
            'GET api/zones',
            'GET api/verify/certificates/{code}',
            'POST api/register',
            'POST api/register/check-email',
            'POST api/login',
            'POST api/auth/google',
            'POST api/forgot-password',
            'POST api/reset-password',
            'POST api/admin/login',
        ];

        foreach ($this->apiRoutes() as $route) {
            foreach ($this->routeMethods($route) as $method) {
                $routeKey = "{$method} {$route->uri()}";

                if (in_array($routeKey, $publicRoutes, true)) {
                    continue;
                }

                $response = $this->callRoute($route, $method);

                $this->assertSame(
                    401,
                    $response->getStatusCode(),
                    "Unauthenticated request to [{$routeKey}] should return 401.",
                );
            }
        }
    }

    public function test_admin_and_superadmin_routes_return_403_for_an_approved_volunteer(): void
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($volunteer);

        $adminRoutes = 0;

        foreach ($this->apiRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $isAdminRestricted = array_filter(
                $middleware,
                static fn (string $item): bool => str_starts_with($item, 'permission:')
                    || str_starts_with($item, 'role:'),
            ) !== [];

            if (! $isAdminRestricted) {
                continue;
            }

            foreach ($this->routeMethods($route) as $method) {
                $adminRoutes++;
                $routeKey = "{$method} {$route->uri()}";
                Cache::flush();
                $response = $this->callRoute($route, $method);

                $this->assertSame(
                    403,
                    $response->getStatusCode(),
                    "Approved volunteer request to admin route [{$routeKey}] should return 403.",
                );
            }
        }

        $this->assertGreaterThan(0, $adminRoutes, 'The audit should cover admin-restricted routes.');
    }

    public function test_per_page_over_fifty_returns_422_on_all_list_endpoints_that_accept_it(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($superadmin);

        foreach ([
            '/api/volunteers?per_page=51',
            '/api/admins?per_page=51',
            '/api/operations?per_page=51',
            '/api/operations/1/signups?per_page=51',
        ] as $url) {
            $this->getJson($url)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['per_page']);
        }
    }

    /**
     * @return array<int, RoutingRoute>
     */
    private function apiRoutes(): array
    {
        return array_values(array_filter(
            $this->app['router']->getRoutes()->getRoutes(),
            static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/'),
        ));
    }

    /**
     * @return array<int, string>
     */
    private function routeMethods(RoutingRoute $route): array
    {
        return array_values(array_filter(
            $route->methods(),
            static fn (string $method): bool => $method !== 'HEAD',
        ));
    }

    private function callRoute(RoutingRoute $route, string $method): \Illuminate\Testing\TestResponse
    {
        $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());

        return $this->call(
            $method,
            '/'.$uri,
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        );
    }
}
