<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class HospedaAdminAccess
{
    public const ASSIGNABLE = [
        'reservas' => 'Consultar reservas',
        'financeiro' => 'Consultar transações',
        'propriedades' => 'Consultar propriedades, calendário e tarifas',
        'conteudo' => 'Editar conteúdo e fotos na Stays',
        'proprietarios' => 'Consultar solicitações de proprietários',
        'afiliados' => 'Consultar afiliados, comissões e histórico',
        'metricas' => 'Consultar métricas do site',
        'avaliacoes' => 'Consultar avaliações',
        'moderacao' => 'Publicar e ocultar avaliações próprias',
        'auditoria' => 'Consultar auditoria administrativa',
    ];

    public const PRESETS = [
        'Suporte' => ['reservas', 'propriedades'],
        'Financeiro' => ['reservas', 'financeiro', 'afiliados'],
        'Operações' => ['reservas', 'propriedades', 'proprietarios'],
        'Marketing' => ['metricas', 'avaliacoes'],
    ];

    /** @return array{name: string, permissions: list<string>, legacyAdmin: bool, legacyReviewer: bool} */
    public function profile(User $user): array
    {
        $email = mb_strtolower(trim($user->email));
        $legacyAdmin = in_array($email, config('services.hospeda.owner_admin_emails', []), true);
        $legacyReviewer = $legacyAdmin || in_array($email, config('services.hospeda.owner_reviewer_emails', []), true);
        if ($legacyAdmin) {
            return ['name' => 'Super Admin', 'permissions' => [...array_keys(self::ASSIGNABLE), 'equipe'], 'legacyAdmin' => true, 'legacyReviewer' => true];
        }

        $assigned = DB::table('hospeda_admin_members as member')
            ->join('hospeda_admin_profiles as profile', 'profile.id', '=', 'member.profile_id')
            ->where('member.user_id', $user->getKey())
            ->first(['profile.name', 'profile.permissions']);
        $decoded = $assigned ? json_decode($assigned->permissions, true) : [];
        $permissions = array_values(array_intersect(array_keys(self::ASSIGNABLE), is_array($decoded) ? $decoded : []));
        if ($legacyReviewer && ! in_array('proprietarios', $permissions, true)) {
            $permissions[] = 'proprietarios';
        }

        return [
            'name' => $assigned->name ?? ($legacyReviewer ? 'Revisor de proprietários' : ''),
            'permissions' => $permissions,
            'legacyAdmin' => false,
            'legacyReviewer' => $legacyReviewer,
        ];
    }

    public function record(User $actor, string $action, string $target): void
    {
        DB::table('hospeda_admin_events')->insert([
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'target' => $target,
            'created_at' => now(),
        ]);
    }
}
