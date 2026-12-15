<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\Noc\Report;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Relatórios de consumo do link e dos clientes (tela, impressão/PDF e CSV).
 */
class ReportController extends Controller
{
    private function params(Request $r): array
    {
        $devices = Device::where('type', 'mikrotik')->orderByDesc('active')->orderBy('name')->get();
        $device = $devices->firstWhere('id', (int) $r->query('rb')) ?? $devices->first();
        $periodo = array_key_exists((string) $r->query('periodo'), Report::PERIODS) ? $r->query('periodo') : 'mes';
        [$de, $ate, $label] = Report::period($periodo, $r->query('de'), $r->query('ate'));

        return compact('devices', 'device', 'periodo', 'de', 'ate', 'label');
    }

    public function index(Request $r)
    {
        $p = $this->params($r);
        if ($p['device']) {
            $p['link'] = Report::link($p['device'], $p['de'], $p['ate']);
            $p['clients'] = Report::clients($p['device'], $p['de'], $p['ate']);
            $p['chart'] = Report::chart($p['link']['days']);
        }
        $p['generated'] = now(config('noc.timezone'));

        return view('reports.index', $p);
    }

    /** Planilha (CSV com ";" e vírgula decimal, abre direto no Excel em português). */
    public function csv(Request $r, string $tipo): StreamedResponse
    {
        abort_unless(in_array($tipo, ['link', 'clientes'], true), 404);
        $p = $this->params($r);
        abort_unless($p['device'], 404);
        $gb = fn ($b) => number_format($b / 1e9, 3, ',', '');

        if ($tipo === 'link') {
            $head = ['Dia', 'Download (GB)', 'Upload (GB)', 'Total (GB)', 'Tempo monitorado (h)'];
            $rows = array_map(fn ($d) => [Report::date($d['day']), $gb($d['down']), $gb($d['up']), $gb($d['down'] + $d['up']),
                number_format($d['seconds'] / 3600, 1, ',', '')], Report::link($p['device'], $p['de'], $p['ate'])['days']);
        } else {
            $head = ['Cliente (PPPoE)', 'Download (GB)', 'Upload (GB)', 'Total (GB)', '% do total', 'Dias com uso', 'Tempo online (h)'];
            $rows = array_map(fn ($c) => [$c['name'], $gb($c['down']), $gb($c['up']), $gb($c['total']),
                number_format($c['share'], 2, ',', ''), $c['days'], number_format($c['seconds'] / 3600, 1, ',', '')],
                Report::clients($p['device'], $p['de'], $p['ate'])['list']);
        }

        $file = sprintf('consumo-%s-%s-a-%s.csv', $tipo === 'link' ? 'link' : 'clientes', $p['de'], $p['ate']);

        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // acentos certos no Excel
            fputcsv($out, $head, ';', '"', '');
            foreach ($rows as $row) {
                // evita que um nome começando com = + - @ vire fórmula na planilha
                $row = array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $row);
                fputcsv($out, $row, ';', '"', '');
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
