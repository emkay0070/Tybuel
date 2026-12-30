<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Media;
use App\Support\PublicFrontendUrl;
use App\Support\UrlOrigins;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class UrlConfigurationTest extends TestCase
{
    public function test_normalizes_malformed_backend_scheme_and_uses_no_production_local_fallback(): void
    {
        $this->assertSame('http://api.example.test', UrlOrigins::backend('http:https://api.example.test/', 'production'));
        $this->assertNull(UrlOrigins::backend(null, 'production'));
        $this->assertNull(UrlOrigins::frontend(null, 'production'));
    }

    public function test_development_has_local_origins_when_environment_values_are_missing(): void
    {
        $this->assertSame('http://localhost', UrlOrigins::backend(null, 'local'));
        $this->assertSame('http://localhost:3000', UrlOrigins::frontend(null, 'local'));
    }

    public function test_missing_production_frontend_origin_is_not_replaced_with_localhost(): void
    {
        config(['app.frontend_url' => null]);

        $this->expectException(\LogicException::class);
        PublicFrontendUrl::to('/portal/invite/token-value');
    }

    public function test_invitation_links_use_configured_public_frontend_origin(): void
    {
        config(['app.frontend_url' => 'https://public.example.test']);

        $customer = new Invitation(['role' => Invitation::ROLE_CUSTOMER]);
        $specialist = new Invitation(['role' => 'specialist']);
        $staff = new Invitation(['role' => Invitation::ROLE_STAFF]);

        $this->assertSame('https://public.example.test/portal/invite/token-value', $customer->publicJoinUrl('token-value'));
        $this->assertSame('https://public.example.test/specialist-portal/invite/token-value', $specialist->publicJoinUrl('token-value'));
        $this->assertSame('https://public.example.test/invite/token-value', $staff->publicJoinUrl('token-value'));
        $this->assertSame(
            'https://public.example.test/specialist-portal/claim?token=claim-token',
            PublicFrontendUrl::to('/specialist-portal/claim?token=claim-token')
        );
    }

    public function test_public_media_urls_use_normalized_backend_origin_and_reject_malformed_absolute_urls(): void
    {
        config([
            'app.url' => 'http://api.example.test',
            'app.frontend_url' => 'https://public.example.test',
            'filesystems.disks.public.url' => 'https://public.example.test/backend/storage',
        ]);

        $this->assertSame(
            'https://public.example.test/backend/storage/services/photo.png',
            Media::legacyImageUrl('services/photo.png')
        );
        $this->assertNull(Media::legacyImageUrl('http:https://api.example.test/storage/photo.png'));
    }

    public function test_cached_laravel_configuration_keeps_normalized_backend_frontend_and_media_origins(): void
    {
        $cacheRelativePath = 'bootstrap/cache/url-config-test-' . bin2hex(random_bytes(8)) . '.php';
        $cachePath = base_path($cacheRelativePath);
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'config:cache'],
            base_path(),
            [
                'APP_ENV' => 'production',
                'APP_URL' => 'http:https://api.example.test/',
                'FRONTEND_URL' => 'https://public.example.test/',
                'APP_CONFIG_CACHE' => $cacheRelativePath,
            ],
            null,
            60
        );

        try {
            $process->mustRun();
            $cached = require $cachePath;

            $this->assertSame('http://api.example.test', $cached['app']['url']);
            $this->assertSame('https://public.example.test', $cached['app']['frontend_url']);
            $this->assertSame('https://public.example.test', $cached['urls']['frontend']);
            $this->assertSame('https://public.example.test/backend/storage', $cached['filesystems']['disks']['public']['url']);
            $this->assertSame(['https://public.example.test'], $cached['cors']['allowed_origins']);
        } finally {
            if (is_file($cachePath)) {
                unlink($cachePath);
            }
        }
    }
}
