<?php

namespace Tests\Feature;

use Tests\TestCase;

class ScreensTest extends TestCase
{
    public function test_pages_open_the_screens_and_everything_else_stays_not_found(): void
    {
        $public = sys_get_temp_dir().'/screens-'.uniqid();
        $this->app->usePublicPath($public);
        $this->getJson('/dashboard/orders')->assertNotFound()->assertJsonPath('success', false); // not installed here

        mkdir("$public/screens", recursive: true);
        file_put_contents("$public/screens/index.html", '<div id="root"></div>');
        foreach (['/', '/dashboard/orders/12', '/t/some-code'] as $page) {
            $headers = $this->get($page)->assertOk()->headers;
            $this->assertStringContainsString('no-cache', $headers->get('Cache-Control'));
            $policy = $headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'self';", $policy);
            $this->assertStringNotContainsString('script-src', $policy); // scripts fall under default-src: our own files only
        }
        foreach (['/api/v1/nothing', '/api', '/screens/assets/old.js', '/storage/menu-items/gone.jpg'] as $address) {
            $this->get($address)->assertNotFound()->assertJsonPath('success', false);
            $this->post($address)->assertStatus(str_starts_with($address, '/api') ? 404 : 405);
        }
        unlink("$public/screens/index.html");
        rmdir("$public/screens");
        rmdir($public);
    }
}
