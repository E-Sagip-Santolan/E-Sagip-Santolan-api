<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

class HealthAndRouteCacheTest extends TestCase
{
    public function test_health_endpoint_returns_expected_json_shape(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonStructure(['status', 'service', 'time'])
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('service', 'esagip-api');
    }

    public function test_application_routes_do_not_use_closures_so_route_cache_succeeds(): void
    {
        $closureRoutes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/') || $route->uri() === '/')
            ->filter(fn (Route $route): bool => $route->getActionName() === 'Closure')
            ->map(fn (Route $route): string => implode('|', $route->methods()).' '.$route->uri())
            ->values()
            ->all();

        $this->assertSame([], $closureRoutes);
    }
}
