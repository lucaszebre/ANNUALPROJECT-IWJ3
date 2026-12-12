<?php

use App\Support\Markdown;

it('renders the Markdown of a lesson', function () {
    expect(Markdown::toSafeHtml("# Titre\n\nDu **gras** et du `code`."))
        ->toContain('<h1>Titre</h1>')
        ->toContain('<strong>gras</strong>')
        ->toContain('<code>code</code>');
});

it('removes raw HTML', function () {
    $html = Markdown::toSafeHtml("<script>alert(1)</script>\n\nTexte <img src=x onerror=alert(1)>");

    expect($html)->not->toContain('<script')->not->toContain('onerror')->not->toContain('<img');
});

it('drops javascript and data links', function () {
    $html = Markdown::toSafeHtml('[clic](javascript:alert(1)) et [image](data:text/html;base64,PHNjcmlwdD4=)');

    expect($html)->not->toContain('javascript:')->not->toContain('data:text/html');
});

it('keeps normal links', function () {
    expect(Markdown::toSafeHtml('[Laravel](https://laravel.com)'))->toContain('href="https://laravel.com"');
});

it('returns null for an empty lesson text', function () {
    expect(Markdown::toSafeHtml(null))->toBeNull()
        ->and(Markdown::toSafeHtml("  \n"))->toBeNull();
});
