<?php

namespace App\Services\Noc;

use RuntimeException;

/**
 * Cliente Telnet simples: recusa todas as opções de negociação (IAC),
 * entende paginação "--More--" e espera pelo prompt do equipamento.
 */
class Telnet
{
    /** @var resource|null */
    private $fp = null;

    private string $log = '';

    public function __construct(private string $host, private int $port = 23, private int $timeout = 10) {}

    public function open(): void
    {
        $fp = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $err, $this->timeout);
        if (! $fp) {
            throw new RuntimeException("Telnet {$this->host}:{$this->port} sem conexão: {$err}");
        }
        stream_set_blocking($fp, false);
        $this->fp = $fp;
    }

    public function close(): void
    {
        if ($this->fp) {
            @fwrite($this->fp, "exit\r\n");
            @fclose($this->fp);
        }
        $this->fp = null;
    }

    public function send(string $line): void
    {
        fwrite($this->fp, $line."\r\n");
    }

    /** Tudo o que foi recebido na sessão (para diagnóstico). */
    public function log(): string
    {
        return $this->log;
    }

    /** Lê o que chegou, tratando os comandos IAC do Telnet. */
    private function readChunk(float $wait): string
    {
        $r = [$this->fp];
        $w = $e = null;
        if (@stream_select($r, $w, $e, (int) $wait, (int) (fmod($wait, 1) * 1e6)) < 1) {
            return '';
        }
        $data = fread($this->fp, 8192);
        if ($data === '' && feof($this->fp)) {
            throw new RuntimeException('A OLT fechou a conexão Telnet');
        }
        $out = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($data[$i]);
            if ($c !== 255) {
                $out .= $data[$i];

                continue;
            }
            $cmd = ord($data[++$i] ?? "\0");
            if ($cmd >= 251 && $cmd <= 254) {          // WILL WONT DO DONT
                $opt = $data[++$i] ?? "\0";
                $reply = in_array($cmd, [251, 252]) ? 254 : 252; // WILL->DONT, DO->WONT
                @fwrite($this->fp, chr(255).chr($reply).$opt);
            } elseif ($cmd === 250) {                   // sub-negociação: pula até IAC SE
                while ($i < $len - 1 && ! (ord($data[$i]) === 255 && ord($data[$i + 1]) === 240)) {
                    $i++;
                }
                $i++;
            } elseif ($cmd === 255) {
                $out .= chr(255);
            }
        }

        return $out;
    }

    /**
     * Lê até um dos padrões (regex) casar com o fim do texto recebido.
     *
     * @return array{0: string, 1: int} [texto, índice do padrão]
     */
    public function waitFor(array $patterns, ?float $timeout = null): array
    {
        $buf = '';
        $deadline = microtime(true) + ($timeout ?? $this->timeout);
        while (microtime(true) < $deadline) {
            $chunk = $this->readChunk(0.3);
            if ($chunk === '') {
                continue;
            }
            $this->log .= $chunk;
            $buf .= $chunk;
            // paginação
            if (preg_match('/(-+\s*more\s*-+|press any key|--press enter--)[^\n]*$/i', $buf, $m)) {
                $buf = substr($buf, 0, -strlen($m[0]));
                fwrite($this->fp, ' ');

                continue;
            }
            foreach ($patterns as $i => $re) {
                if (preg_match($re, $buf)) {
                    return [$buf, $i];
                }
            }
        }
        throw new RuntimeException('Tempo esgotado esperando resposta da OLT');
    }
}
