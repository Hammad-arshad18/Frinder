<?php

namespace Tests\Feature;

use Tests\TestCase;

class SiteTest extends TestCase
{
    public function test_the_homepage_offers_the_android_download(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Dating with', false)
            ->assertSee(asset(config('frinder.android.apk')), false)
            ->assertSee('Android '.config('frinder.android.min_android').' or newer')
            ->assertSee(route('legal', 'privacy'), false);
    }

    public function test_legal_texts_render_as_pages(): void
    {
        $this->get('/legal/terms')
            ->assertOk()
            ->assertSee('Terms of Service')
            ->assertSee('<h2>', false)
            ->assertSee('Version '.config('frinder.legal.terms_version'));

        $this->get('/legal/privacy')->assertOk()->assertSee('Privacy Policy');
        $this->get('/legal/nope')->assertNotFound();
    }

    public function test_the_legal_json_for_the_app_is_unchanged(): void
    {
        $this->getJson('/api/legal/safety')->assertOk()->assertJsonPath('slug', 'safety');
    }
}
