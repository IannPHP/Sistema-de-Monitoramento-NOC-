<?php

namespace App\Mail;

use App\Models\Contact;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * E-mail padrão de alarme do NOC, com as logos da CODEXBOX e do cliente.
 */
class AlarmeMail extends Mailable
{
    public const LEVELS = [
        'desastre' => ['DESASTRE', '#c62828'],
        'critico' => ['CRÍTICO', '#e0592a'],
        'atencao' => ['ATENÇÃO', '#c99500'],
        'ok' => ['NORMALIZADO', '#0a8f1e'],
        'info' => ['AVISO', '#3b70a2'],
        'teste' => ['TESTE', '#3b70a2'],
    ];

    /** Título curto de cada tipo de ocorrência. */
    public const TITLES = [
        'link' => 'Queda de link',
        'pppoe' => 'Queda em massa de PPPoE',
        'pppoe_cliente' => 'Cliente PPPoE caiu',
        'porta' => 'Porta de equipamento caiu',
        'equipamento' => 'Equipamento sem resposta',
        'link_cheio' => 'Link acima do limite de uso',
        'outros' => 'Alerta da rede',
        'teste' => 'E-mail de teste do NOC',
    ];

    public function __construct(
        public string $level,
        public string $category,
        public string $source,
        public string $text,
        public array $details = [],
        public ?int $ts = null,
    ) {
        $this->ts ??= time();
    }

    public static function teste(?Contact $c = null): self
    {
        return new self('teste', 'teste', 'Painel NOC',
            'Este é um e-mail de teste do sistema de alarmes. Quando houver queda de link ou queda em massa de PPPoE, o aviso chega neste formato.',
            array_filter([
                'Destinatário' => $c?->name,
                'Avisos que recebe' => $c ? implode(', ', array_map(fn ($e) => self::TITLES[$e] ?? $e, $c->events ?? [])) : null,
            ]));
    }

    public function title(): string
    {
        $t = self::TITLES[$this->category] ?? self::TITLES['outros'];

        return $this->level === 'ok' && $this->category !== 'teste' ? "{$t}: normalizado" : $t;
    }

    public function envelope(): Envelope
    {
        [$tag] = self::LEVELS[$this->level] ?? self::LEVELS['info'];

        return new Envelope(subject: "[{$tag}] ".config('noc.client_name')." · {$this->title()} · {$this->source}");
    }

    public function content(): Content
    {
        [$tag, $color] = self::LEVELS[$this->level] ?? self::LEVELS['info'];
        $when = (new \DateTime('@'.$this->ts))->setTimezone(new \DateTimeZone(config('noc.timezone')));

        return new Content(view: 'emails.alarme', with: [
            'tag' => $tag, 'color' => $color, 'title' => $this->title(), 'when' => $when->format('d/m/Y H:i:s'),
            'client' => config('noc.client_name'), 'url' => rtrim((string) config('app.url'), '/'),
        ]);
    }
}
