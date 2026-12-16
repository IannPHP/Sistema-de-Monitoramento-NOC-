<?php

namespace App\Http\Controllers;

use App\Models\Alarm;
use App\Models\Device;
use App\Services\Noc\Alarms;
use Illuminate\Http\Request;

/** Tela de alarmes estilo Zabbix: lista, reconhecimento e comentários. */
class AlarmController extends Controller
{
    public const STATUS = ['ativos' => 'Ativos', 'resolvidos' => 'Resolvidos', 'todos' => 'Todos'];

    public function index(Request $request)
    {
        $status = array_key_exists($request->query('status'), self::STATUS) ? $request->query('status') : 'ativos';
        $device = $request->integer('equipamento') ?: null;
        $level = array_key_exists($request->query('nivel'), Alarm::LEVELS) ? $request->query('nivel') : null;
        $pending = $request->boolean('pendentes');
        $days = 30;

        $q = Alarm::query()->withCount('notes')->with('notes')
            ->when($device, fn ($q) => $q->where('device_id', $device))
            ->when($level, fn ($q) => $q->where('level', $level))
            ->when($pending, fn ($q) => $q->whereNull('acked_at'));
        match ($status) {
            'ativos' => $q->whereNull('resolved_at'),
            'resolvidos' => $q->whereNotNull('resolved_at')->where('started_at', '>=', time() - $days * 86400),
            default => $q->where(fn ($w) => $w->whereNull('resolved_at')->orWhere('started_at', '>=', time() - $days * 86400)),
        };
        $alarms = $q->orderByDesc('started_at')->orderByDesc('id')->limit(500)->get();

        $open = Alarm::whereNull('resolved_at');
        $summary = [
            'ativos' => (clone $open)->count(),
            'desastre' => (clone $open)->where('level', 'desastre')->count(),
            'critico' => (clone $open)->where('level', 'critico')->count(),
            'atencao' => (clone $open)->where('level', 'atencao')->count(),
            'pendentes' => (clone $open)->whereNull('acked_at')->count(),
        ];

        return view('alarms.index', [
            'alarms' => $alarms, 'status' => $status, 'device' => $device, 'level' => $level, 'pending' => $pending,
            'devices' => Device::orderBy('name')->get(['id', 'name']), 'summary' => $summary, 'days' => $days,
            'canAck' => $request->user()->canManageDevices(),
        ]);
    }

    public function update(Request $request, Alarm $alarm)
    {
        $data = $request->validate([
            'acao' => 'required|in:comentar,reconhecer,desfazer',
            'mensagem' => 'nullable|string|max:1000',
        ], [], ['mensagem' => 'mensagem']);
        if ($data['acao'] === 'comentar' && trim((string) ($data['mensagem'] ?? '')) === '') {
            return back()->withErrors(['mensagem' => 'Escreva uma mensagem ou marque o reconhecimento.']);
        }
        $action = ['comentar' => 'comentario', 'reconhecer' => 'reconheceu', 'desfazer' => 'desfez'][$data['acao']];
        Alarms::note($alarm, $request->user(), $action, $data['mensagem'] ?? null);

        $msg = ['reconheceu' => 'Alarme reconhecido.', 'desfez' => 'Reconhecimento desfeito.', 'comentario' => 'Comentário salvo.'][$action];

        return redirect()->to(url()->previous(route('alarms')))->with('ok', $msg);
    }
}
