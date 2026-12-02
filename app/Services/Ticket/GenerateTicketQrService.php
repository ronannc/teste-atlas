<?php

namespace App\Services\Ticket;

use App\Models\Ticket;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class GenerateTicketQrService
{
    /**
     * QR code do ingresso em SVG. O conteúdo é SÓ o código único do ingresso: nada de CPF, nome ou assento.
     * Quem confere na entrada consulta o código no sistema.
     */
    public function execute(Ticket $ticket): string
    {
        $renderer = new ImageRenderer(new RendererStyle(300, 2), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString($ticket->code);
    }
}
