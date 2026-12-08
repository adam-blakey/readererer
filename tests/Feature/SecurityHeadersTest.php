<?php

use App\Enums\UserRole;

it('sends the security headers on pages', function () {
    $response = $this->get('/login')->assertOk();

    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("script-src 'self' 'nonce-")
        ->toContain("frame-ancestors 'none'")
        ->and($response->headers->all())->toMatchArray([
            'x-frame-options' => ['DENY'],
            'x-content-type-options' => ['nosniff'],
            'cross-origin-opener-policy' => ['same-origin'],
            'cross-origin-embedder-policy' => ['credentialless'],
            'cross-origin-resource-policy' => ['same-origin'],
        ])
        ->and($response->headers->has('Permissions-Policy'))->toBeTrue();
});

it('does not set the script-readable XSRF-TOKEN cookie', function () {
    expect(collect($this->get('/login')->headers->getCookies())->map->getName())
        ->not->toContain('XSRF-TOKEN');
});

it('sends redirects without a body', function () {
    $this->get('/dashboard')->assertRedirect()->assertContent('');
});

it('gives scripts the policy nonce, keeps Cloudflare Rocket Loader off them and renders no inline event handlers', function () {
    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('terms.create'))->assertOk();

    preg_match("/'nonce-([^']+)'/", $response->headers->get('Content-Security-Policy'), $nonce);

    preg_match_all('/<script\b[^>]*>/', $response->getContent(), $scripts);

    expect($response->getContent())
        ->toContain('<script data-cfasync="false" nonce="'.$nonce[1].'">')
        ->not->toMatch('/<[^>]+\son[a-z]+="/')
        ->and($scripts[0])->not->toBeEmpty()->each->toContain('data-cfasync="false"');
});

it('allows only the image origins the page renders', function () {
    $user = make_user(attributes: ['image' => 'https://cdn.example.org:8443/me.png']);

    $policy = $this->actingAs($user)->get(route('users.show', $user))->assertOk()->headers->get('Content-Security-Policy');

    expect($policy)->toContain("img-src 'self' data: https://cdn.example.org:8443;")
        ->and($this->get(route('login'))->headers->get('Content-Security-Policy'))->toContain("img-src 'self' data:;");
});

it('leaves out image hosts that could break the policy', function () {
    $user = make_user(attributes: ['image' => 'https://evil.example;script-src *.example/me.png']);

    expect($this->actingAs($user)->get(route('users.show', $user))->headers->get('Content-Security-Policy'))
        ->toContain("img-src 'self' data:;")
        ->not->toContain('evil');
});

it('sends a Referrer-Policy, and HSTS only over HTTPS', function () {
    expect($this->get('/login')->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($this->get('http://localhost/login')->headers->has('Strict-Transport-Security'))->toBeFalse()
        ->and($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains');
});

it('does not allow http image origins', function () {
    $user = make_user(attributes: ['image' => 'http://cdn.example.org/me.png']);

    expect($this->actingAs($user)->get(route('users.show', $user))->headers->get('Content-Security-Policy'))
        ->toContain("img-src 'self' data:;")
        ->not->toContain('cdn.example.org');
});
