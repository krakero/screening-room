<?php

use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_scheme-probe', fn () => url('/build/app.css'));
});

test('a trusted proxy forwarding https makes generated urls https', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'screening.example.com'])
        ->get('/_scheme-probe')
        ->assertSeeText('https://screening.example.com/build/app.css');
});

test('forwarded headers from an untrusted address are ignored', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example.com'])
        ->get('/_scheme-probe')
        ->assertDontSeeText('https://')
        ->assertDontSeeText('evil.example.com');
});
