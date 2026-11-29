@extends('layouts.dashboard', ['pageTitle' => 'Mi Perfil', 'activeSection' => null])

@section('content')
<style>
    .page-inner { max-width:none; }
    .profile-page { width:100%; }
    .profile-photo-row { display:flex; align-items:center; gap:1.125rem; padding-bottom:1.25rem; margin-bottom:1.25rem; border-bottom:1px solid var(--body-border); }
    .profile-photo { position:relative; display:grid; place-items:center; width:80px; height:80px; flex:none; overflow:hidden; border-radius:1rem; color:#fff; background:linear-gradient(135deg,#4f6ef7,#8b5cf6); font-size:1.75rem; font-weight:800; }
    .profile-photo img { position:absolute; inset:0; display:block; width:100%; height:100%; object-fit:cover; }
    .profile-photo-actions { min-width:0; }
    .profile-photo-actions p { margin:.35rem 0 0; color:var(--body-text-muted); font-size:.775rem; }
    .profile-file-input { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
    .profile-file-input:focus-visible + .profile-file-label { outline:0; box-shadow:0 0 0 3px rgba(79,110,247,.22); }
    .profile-file-name { display:block; max-width:300px; overflow:hidden; color:var(--body-text-muted); font-size:.775rem; text-overflow:ellipsis; white-space:nowrap; }
    .profile-field { margin-bottom:1rem; }
    .profile-feedback { margin-bottom:1rem; padding:.75rem 1rem; border:1px solid transparent; border-radius:.625rem; font-size:.845rem; line-height:1.5; }
    .profile-document-avatar { width:64px; height:64px; border-radius:50%; object-fit:cover; }
    @media(max-width:575px) { .profile-photo-row { align-items:flex-start; } .profile-photo { width:64px; height:64px; border-radius:.875rem; font-size:1.4rem; } }
</style>

@if($personal)
    @include('profile.ficha', [
        'mostrarEdicionCuenta' => !$isEmployeeProfile,
    ])
@elseif($isEmployeeProfile)
    <div class="card-hr"><div class="card-bd">Tu cuenta todavía no tiene una ficha de personal vinculada. Contacta al administrador de tu empresa.</div></div>
@else
    @include('profile.cuenta')
@endif
@endsection
