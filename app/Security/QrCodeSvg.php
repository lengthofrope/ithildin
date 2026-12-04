<?php

namespace App\Security;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Renders text as a QR code in SVG on the server, so the TOTP secret never reaches a third-party service.
 */
class QrCodeSvg
{
    /**
     * Edge length of the rendered code in SVG user units; the stylesheet sizes the element.
     */
    private const int SIZE = 256;

    /**
     * Render the data as an SVG element without the XML declaration, ready to inline in HTML.
     */
    public function render(string $data): string
    {
        $renderer = new ImageRenderer(new RendererStyle(self::SIZE, 2), new SvgImageBackEnd());

        return trim(preg_replace('/^<\?xml[^>]*\?>/', '', (new Writer($renderer))->writeString($data)));
    }
}
