@extends('layouts.app')
@section('title', 'Branch staff')
@push('styles')
<link rel="stylesheet" href="{{ asset('pos.css') }}">
@endpush
@section('content')
<div class="counter">
    <header class="counter-head"><div><div class="counter-brand">ZAVENTRA HOLDINGS</div><h1>Branch staff</h1><p>Assign staff to an active branch and control their workspace access.</p></div></header>
    <nav class="counter-links"><a href="{{ route('pos-settings.edit') }}">Counter settings</a><a href="{{ route('pos.create') }}">Courier POS</a></nav>
    @if(session('success'))<p class="counter-box">{{ session('success') }}</p>@endif
    @if($errors->any())<ul class="counter-alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <section class="counter-box">
        <h2>Create or update staff</h2>
        @foreach($staff->concat([null]) as $employee)
        <form method="post" action="{{ route('branch-staff.save', $employee ? ['id'=>$employee->id] : []) }}" class="counter-toolbar counter-setting">@csrf
            <label>Name<input name="name" required value="{{ $employee?->name }}"></label>
            <label>Email<input name="email" type="email" required value="{{ $employee?->email }}"></label>
            <label>Branch<select name="branch_id" required>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected($employee?->branch_id == $branch->id)>{{ $branch->name }}</option>@endforeach</select></label>
            <label>Role<select name="role" required>@foreach($roles as $role)<option value="{{ $role }}" @selected($employee?->role === $role)>{{ ucfirst(str_replace('_',' ',$role)) }}</option>@endforeach</select></label>
            <label>Status<select name="status"><option value="active">Active</option><option value="blocked" @selected($employee?->status !== null && $employee->status !== 'active')>Blocked</option></select></label>
            <label>{{ $employee ? 'Change password' : 'Initial password' }}<input name="password" type="password" autocomplete="new-password" minlength="16" @required(!$employee)></label>
            <button class="counter-primary">{{ $employee ? 'Save' : 'Create' }}</button>
        </form>
        @endforeach
    </section>
</div>
@endsection
