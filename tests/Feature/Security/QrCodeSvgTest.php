<?php

use App\Security\QrCodeSvg;

it('renders the data as an inline SVG element without style attributes or a script', function () {
    $svg = app(QrCodeSvg::class)->render('otpauth://totp/Ithildin:galadriel?secret=ABCDEFGH&issuer=Ithildin');

    expect($svg)->toStartWith('<svg')
        ->and($svg)->toContain('<svg')
        ->and($svg)->not->toContain('style=')
        ->and($svg)->not->toContain('<script');
});

it('renders different data as a different code', function () {
    $renderer = app(QrCodeSvg::class);

    expect($renderer->render('otpauth://totp/a?secret=AAAA'))->not->toBe($renderer->render('otpauth://totp/b?secret=BBBB'));
});
