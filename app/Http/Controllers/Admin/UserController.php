<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Administração dos logins do painel (só Administrador).
 */
class UserController extends Controller
{
    public function index()
    {
        return view('admin.users.index', ['users' => User::orderBy('name')->get()]);
    }

    public function create()
    {
        return view('admin.users.form', ['user' => new User(['role' => 'visualizador', 'active' => true])]);
    }

    public function edit(User $user)
    {
        return view('admin.users.form', ['user' => $user]);
    }

    public function store(Request $r)
    {
        $v = $this->validated($r, null);
        $u = User::create($v + ['active' => $r->boolean('active')]);
        Store::addEvent('info', 'Administração', "{$r->user()->name} criou o login {$u->email} ({$u->roleName()})");

        return redirect()->route('admin.users.index')->with('ok', "Login {$u->email} criado.");
    }

    public function update(Request $r, User $user)
    {
        $v = $this->validated($r, $user);
        if (blank($v['password'] ?? null)) {
            unset($v['password']);
        }
        $active = $r->boolean('active');
        // ninguém tira o próprio acesso de administrador sem querer
        if ($user->is($r->user()) && ($v['role'] !== 'admin' || ! $active)) {
            return back()->withInput()->withErrors(['role' => 'Você não pode tirar seu próprio acesso de administrador.']);
        }
        $user->update($v + ['active' => $active]);
        Store::addEvent('info', 'Administração', "{$r->user()->name} alterou o login {$user->email} ({$user->roleName()})");

        return redirect()->route('admin.users.index')->with('ok', "Login {$user->email} atualizado.");
    }

    public function destroy(Request $r, User $user)
    {
        if ($user->is($r->user())) {
            return back()->withErrors(['email' => 'Você não pode apagar o próprio login.']);
        }
        $email = $user->email;
        $user->delete();
        Store::addEvent('info', 'Administração', "{$r->user()->name} apagou o login {$email}");

        return redirect()->route('admin.users.index')->with('ok', "Login {$email} apagado.");
    }

    private function validated(Request $r, ?User $user): array
    {
        $r->merge(['email' => strtolower((string) $r->input('email'))]);

        return $r->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user?->id)],
            'role' => 'required|in:'.implode(',', array_keys(User::ROLES)),
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8', 'confirmed'],
        ], [
            'email.unique' => 'Já existe um login com esse e-mail.',
            'password.min' => 'A senha precisa ter pelo menos 8 caracteres.',
            'password.confirmed' => 'As duas senhas não conferem.',
        ]);
    }
}
