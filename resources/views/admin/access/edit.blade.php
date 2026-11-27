<x-app-layout :title="'Akses '.$employee->name">
    <h1 class="text-page">{{ $employee->name }}</h1>
    <p class="mb-4 text-sm text-slate-500">{{ $employee->username }} · {{ $employee->department?->name ?? 'Tanpa departemen' }} · {{ $employee->position_title ?? '—' }}</p>

    <form method="POST" action="{{ route('admin.access.update', $employee) }}" class="card max-w-2xl space-y-5 p-6">
        @csrf
        @method('PUT')
        @php($user = $employee->user)

        <label class="flex items-center gap-2 text-sm font-medium">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $user?->is_active ?? true))>
            {{ __('Boleh memakai aplikasi ini') }}
        </label>

        <div>
            <label for="role" class="label">{{ __('Peran') }}</label>
            @if (\App\Support\PortalClient::requiresPortal())
                <p class="mt-1 text-xs text-slate-500">{{ __('Peran diatur di portal (Pengguna → akses Checklist Kerjaan).') }}</p>
            @endif
            <select id="role" name="role" class="input" @disabled(\App\Support\PortalClient::requiresPortal())>
                @foreach ($roles as $role)
                    <option value="{{ $role->value }}" @selected(old('role', $user?->role->value ?? 'staff') === $role->value)>{{ $role->label() }}</option>
                @endforeach
            </select>
            @error('role') <p class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="position_id" class="label">{{ __('Jabatan checklist (menentukan daftar tugas harian)') }}</label>
            <select id="position_id" class="input cursor-not-allowed bg-slate-50 text-slate-500" disabled aria-describedby="position-help">
                <option value="">{{ __('— Belum diatur —') }}</option>
                @foreach ($positions->groupBy(fn ($p) => $p->department->name) as $departmentName => $group)
                    <optgroup label="{{ $departmentName }}">
                        @foreach ($group as $position)
                            <option value="{{ $position->id }}" @selected($employee->checklist_position_id === $position->id)>{{ $position->name }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <p id="position-help" class="mt-1 text-xs text-slate-500">
                {{ __('Jabatan checklist diatur di') }} <a href="{{ route('team.positions.edit') }}" class="font-semibold text-sky-700 hover:underline">{{ __('Tim → Jabatan') }}</a>.
            </p>
        </div>

        <fieldset>
            <legend class="label">{{ __('Departemen yang direview (khusus HOD)') }}</legend>
            <div class="grid gap-1 sm:grid-cols-2">
                @php($selected = old('departments', $user?->departments->pluck('id')->all() ?? []))
                @foreach ($departments as $department)
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="departments[]" value="{{ $department->id }}" @checked(in_array($department->id, $selected))>
                        {{ $department->name }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div class="flex justify-end gap-2">
            <a href="{{ route('admin.access.index') }}" class="btn-secondary">{{ __('Batal') }}</a>
            <button class="btn-primary">{{ __('Simpan') }}</button>
        </div>
    </form>
</x-app-layout>
