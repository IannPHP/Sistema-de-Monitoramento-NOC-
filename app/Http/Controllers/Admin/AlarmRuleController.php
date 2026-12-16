<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Alarm;
use App\Models\AlarmRule;
use App\Models\Check;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Administração → Regras de alarme: o que alarma e com qual classe. */
class AlarmRuleController extends Controller
{
    public function index()
    {
        AlarmRule::forget();

        return view('admin.rules.index', [
            'rules' => AlarmRule::all_(),
            'custom' => Check::with('device:id,name')->whereNotNull('severity')->orderBy('device_id')->get(),
        ]);
    }

    public function update(Request $request)
    {
        $codes = array_keys(AlarmRule::RULES);
        $data = $request->validate([
            'regras' => 'required|array',
            'regras.*.level' => ['required', Rule::in(array_keys(Alarm::LEVELS))],
            'regras.*.active' => 'nullable|boolean',
        ]);
        foreach ($codes as $code) {
            $row = $data['regras'][$code] ?? null;
            if ($row === null) {
                continue;
            }
            AlarmRule::updateOrCreate(['code' => $code], ['level' => $row['level'], 'active' => ! empty($row['active'])]);
        }

        return redirect()->route('admin.rules.index')->with('ok', 'Regras de alarme salvas. Valem a partir da próxima coleta.');
    }

    public function reset()
    {
        AlarmRule::query()->delete();
        AlarmRule::forget();

        return redirect()->route('admin.rules.index')->with('ok', 'Regras de alarme voltaram ao padrão.');
    }
}
