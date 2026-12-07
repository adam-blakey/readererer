<?php

test('the bundled logo has a light and a dark version, each hidden in the other theme', function () {
    config(['app.readererer_logo' => null, 'app.name' => 'Readererer']);

    $this->blade('<x-logo class="navbar-brand-image" />')
        ->assertSee('<img class="hide-theme-dark navbar-brand-image" alt="Readererer"', false)
        ->assertSee('<img class="hide-theme-light navbar-brand-image" alt="Readererer"', false);
});

test('an uploaded logo is shown as it is in both themes', function () {
    config(['app.readererer_logo' => 'https://example.com/logo.png', 'app.name' => 'Readererer']);

    $this->blade('<x-logo class="navbar-brand-image" />')
        ->assertSee('<img class="navbar-brand-image" alt="Readererer" src="https://example.com/logo.png">', false)
        ->assertDontSee('hide-theme', false);
});

test('the guest pages show the logo through the component', function () {
    config(['app.readererer_logo' => null]);

    $this->get(route('login'))->assertSee('hide-theme-light', false);
    $this->get(route('password.request'))->assertSee('hide-theme-light', false);
});
