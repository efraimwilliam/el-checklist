<?php

namespace App\Chat;

use App\Models\Department;
use App\Models\GuestRequest;
use App\Models\GuestRequestKind;
use App\Models\IssueCategory;
use App\Models\QuickTerm;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Ekspor / impor kamus ketik bebas lewat Excel: lembar "Kata" (Kelompok | Jenis / kategori | Kata), "Jenis permintaan" dan
 * "Kategori kendala" (yang baru dibuat). Impor hanya MENAMBAH (kata yang sudah ada dilewati, jenis / kategori yang sudah ada tidak
 * diubah) dan dua langkah: `parse` memeriksa dan menghasilkan rencana + kesalahan, `apply` menyimpan rencana yang bebas kesalahan.
 */
final class QuickTermImport
{
    public const LABELS = [
        'request_word' => 'Kata minta', 'urgent' => 'Mendesak', 'ignore' => 'Bukan kendala', 'lost' => 'Barang tertinggal',
        'claim' => 'Ambil tugas (balasan)', 'done' => 'Selesaikan tugas (balasan)', 'item' => 'Permintaan', 'issue' => 'Kendala',
    ];

    private const MAX_ROWS = 5000;

    /** @return list<array{title: string, headers: list<string>, rows: list<list<mixed>>}> */
    public static function export(): array
    {
        $kinds = GuestRequest::kinds()->all();
        $categories = IssueCategory::pluck('name', 'id');
        $order = array_flip(array_keys(self::LABELS));
        $rows = QuickTerm::all()->sortBy(fn (QuickTerm $t) => [$order[$t->group] ?? 99, $t->target, $t->term])->map(fn (QuickTerm $t) => [
            self::LABELS[$t->group] ?? $t->group,
            match ($t->group) {
                'item' => $kinds->get($t->target)?->label ?? $t->target,
                'issue' => $categories[(int) $t->target] ?? $t->target,
                default => '',
            },
            $t->term,
        ])->values()->all();

        return [
            ['title' => 'Kata', 'headers' => ['Kelompok', 'Jenis / kategori', 'Kata'], 'rows' => $rows],
            ['title' => 'Jenis permintaan', 'headers' => ['Nama', 'Pakai jumlah', 'Departemen tujuan', 'Aktif'], 'rows' => $kinds->map(fn ($k) => [
                $k->label, $k->has_quantity ? 'Ya' : 'Tidak', $k->department?->name ?? '', $k->is_active ? 'Ya' : 'Tidak',
            ])->values()->all()],
            ['title' => 'Kategori kendala', 'headers' => ['Nama', 'Departemen tujuan', 'Aktif'], 'rows' => IssueCategory::with('department')->orderBy('sort')->get()->map(fn ($c) => [
                $c->name, $c->department?->name ?? '', $c->is_active ? 'Ya' : 'Tidak',
            ])->all()],
            ['title' => 'Petunjuk', 'headers' => ['Petunjuk'], 'rows' => array_map(fn ($line) => [$line], self::HELP)],
        ];
    }

    public const HELP = [
        'Lembar Kata: satu baris = satu kata. Kelompok: Kata minta, Mendesak, Bukan kendala, Barang tertinggal, Ambil tugas (balasan), Selesaikan tugas (balasan), Permintaan, Kendala.',
        'Kelompok Permintaan: isi kolom "Jenis / kategori" dengan nama jenis permintaan. Kelompok Kendala: nama kategori kendala. Kelompok lain: kosongkan kolom itu.',
        'Jenis atau kategori BARU: tulis di lembar "Jenis permintaan" / "Kategori kendala", lalu pakai namanya di lembar Kata.',
        'Penulisan kata: huruf kecil biasa. "*" di akhir = boleh diikuti huruf apa pun (towel* = towels). Minimal 2 huruf, maksimal 60.',
        'Impor hanya MENAMBAH: kata yang sudah ada dilewati, jenis / kategori yang sudah ada tidak diubah. Menghapus atau memindahkan kata dilakukan di halaman Kamus ketik bebas.',
        'Departemen tujuan harus sama dengan nama departemen di aplikasi; kosong = bawaan (Housekeeping untuk permintaan).',
    ];

    /**
     * Periksa berkas dan susun rencana tanpa menyimpan apa pun.
     *
     * @return array{terms: list<array{group: string, kind: ?string, category: ?string, term: string}>, kinds: list<array<string, mixed>>, categories: list<array<string, mixed>>, skipped: int, errors: list<string>}
     */
    public function parse(string $path): array
    {
        $plan = ['terms' => [], 'kinds' => [], 'categories' => [], 'skipped' => 0, 'errors' => []];
        try {
            $book = IOFactory::load($path);
        } catch (\Throwable) {
            return ['errors' => [__('Berkas tidak bisa dibaca. Gunakan berkas .xlsx hasil ekspor kamus.')]] + $plan;
        }
        $sheet = fn (string $title) => collect($book->getSheetNames())->first(fn ($name) => Str::lower($name) === Str::lower($title));
        $read = function (string $title) use ($book, $sheet): array {
            $name = $sheet($title);

            return $name ? array_slice($book->getSheetByName($name)->toArray(null, true, false, false), 1, self::MAX_ROWS) : [];
        };
        $cell = fn (array $row, int $i) => trim((string) ($row[$i] ?? ''));
        $yes = fn (string $v, bool $default) => $v === '' ? $default : in_array(Str::lower($v), ['ya', 'y', 'yes', '1', 'true', 'aktif'], true);
        $departments = Department::where('is_active', true)->get()->keyBy(fn ($d) => Str::lower($d->name));
        $deptId = function (string $name, string $where) use ($departments, &$plan) {
            if ($name === '') {
                return null;
            }
            $d = $departments->get(Str::lower($name));
            $d || $plan['errors'][] = "{$where}: ".__('departemen ":name" tidak ditemukan.', ['name' => $name]);

            return $d?->id;
        };

        // Jenis permintaan dan kategori kendala yang ada / yang akan dibuat (kunci = nama huruf kecil).
        $kindsKnown = GuestRequest::kinds()->all()->mapWithKeys(fn ($k) => [Str::lower($k->label) => true])->all();
        $categoriesKnown = IssueCategory::pluck('name')->mapWithKeys(fn ($n) => [Str::lower($n) => true])->all();
        foreach ($read('Jenis permintaan') as $i => $row) {
            $name = $cell($row, 0);
            if ($name === '' || isset($kindsKnown[Str::lower($name)])) {
                continue;
            }
            $kindsKnown[Str::lower($name)] = true;
            $plan['kinds'][] = ['label' => mb_substr($name, 0, 80), 'has_quantity' => $yes($cell($row, 1), true), 'department_id' => $deptId($cell($row, 2), 'Jenis permintaan baris '.($i + 2)), 'is_active' => $yes($cell($row, 3), true)];
        }
        foreach ($read('Kategori kendala') as $i => $row) {
            $name = $cell($row, 0);
            if ($name === '' || isset($categoriesKnown[Str::lower($name)])) {
                continue;
            }
            $categoriesKnown[Str::lower($name)] = true;
            $plan['categories'][] = ['name' => mb_substr($name, 0, 100), 'department_id' => $deptId($cell($row, 1), 'Kategori kendala baris '.($i + 2)), 'is_active' => $yes($cell($row, 2), true)];
        }

        $groups = [];
        foreach (self::LABELS as $key => $label) {
            $groups[Str::lower($key)] = $key;
            $groups[Str::lower($label)] = $key;
            $groups[Str::lower(trim(preg_replace('~\(.*?\)~', '', $label)))] = $key;
        }
        $existing = QuickTerm::all()->mapWithKeys(fn ($t) => [$t->group.'|'.$t->target.'|'.$t->term => true])->all();
        $kindKeys = GuestRequest::kinds()->all()->mapWithKeys(fn ($k) => [Str::lower($k->label) => $k->key])->all();
        $categoryIds = IssueCategory::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [Str::lower($n) => (string) $id])->all();
        $seen = [];
        foreach ($read('Kata') as $i => $row) {
            [$groupText, $targetText, $termText] = [$cell($row, 0), $cell($row, 1), $cell($row, 2)];
            if ($groupText === '' && $termText === '') {
                continue;
            }
            $where = 'Kata baris '.($i + 2);
            $group = $groups[Str::lower($groupText)] ?? null;
            $term = QuickTerm::normalize($termText);
            if (! $group) {
                $plan['errors'][] = "{$where}: ".__('kelompok ":g" tidak dikenal.', ['g' => $groupText]);
            } elseif (mb_strlen(rtrim($term, '*')) < 2 || mb_strlen($term) > 60 || ! preg_match('~\p{L}~u', $term)) {
                $plan['errors'][] = "{$where}: ".__('kata ":t" harus 2 sampai 60 karakter dan berisi huruf.', ['t' => $termText]);
            } elseif ($group === 'item' && $targetText === '' || $group === 'issue' && $targetText === '') {
                $plan['errors'][] = "{$where}: ".__('isi kolom Jenis / kategori.');
            } elseif ($group === 'item' && ! isset($kindsKnown[Str::lower($targetText)])) {
                $plan['errors'][] = "{$where}: ".__('jenis permintaan ":n" belum ada (tambahkan di lembar Jenis permintaan).', ['n' => $targetText]);
            } elseif ($group === 'issue' && ! isset($categoriesKnown[Str::lower($targetText)])) {
                $plan['errors'][] = "{$where}: ".__('kategori kendala ":n" belum ada (tambahkan di lembar Kategori kendala).', ['n' => $targetText]);
            } else {
                $target = match ($group) {
                    'item' => $kindKeys[Str::lower($targetText)] ?? 'new:'.Str::lower($targetText),
                    'issue' => $categoryIds[Str::lower($targetText)] ?? 'new:'.Str::lower($targetText),
                    default => null,
                };
                $key = $group.'|'.$target.'|'.$term;
                if (isset($existing[$key]) || isset($seen[$key])) {
                    $plan['skipped']++;
                } else {
                    $seen[$key] = true;
                    $plan['terms'][] = ['group' => $group, 'kind' => in_array($group, ['item', 'issue'], true) ? $targetText : null, 'target' => $target, 'term' => $term];
                }
            }
        }
        if (count($plan['errors']) > 50) {
            $plan['errors'] = [...array_slice($plan['errors'], 0, 50), __('… dan kesalahan lainnya.')];
        }

        return $plan;
    }

    /** Simpan rencana yang sudah diperiksa. @return array{terms: int, kinds: int, categories: int} */
    public function apply(array $plan): array
    {
        $count = ['terms' => 0, 'kinds' => 0, 'categories' => 0];
        $newKinds = [];
        $newCategories = [];
        foreach ($plan['kinds'] as $kind) {
            $base = Str::limit(Str::slug($kind['label'], '_'), 32, '') ?: 'jenis';
            $key = $base;
            for ($n = 2; GuestRequestKind::where('key', $key)->exists(); $n++) {
                $key = $base.'_'.$n;
            }
            GuestRequestKind::create(['key' => $key, 'label' => $kind['label'], 'has_quantity' => $kind['has_quantity'], 'department_id' => $kind['department_id'], 'is_active' => $kind['is_active'],
                'sort' => (int) GuestRequestKind::where('key', '!=', 'other')->max('sort') + 1]);
            $newKinds[Str::lower($kind['label'])] = $key;
            $count['kinds']++;
        }
        $count['kinds'] && GuestRequestKind::where('key', 'other')->update(['sort' => (int) GuestRequestKind::max('sort') + 10]);
        foreach ($plan['categories'] as $category) {
            $created = IssueCategory::create(['name' => $category['name'], 'department_id' => $category['department_id'], 'is_active' => $category['is_active'], 'sort' => (int) IssueCategory::max('sort') + 1]);
            $newCategories[Str::lower($category['name'])] = (string) $created->id;
            $count['categories']++;
        }
        foreach ($plan['terms'] as $row) {
            $target = $row['target'];
            if (is_string($target) && str_starts_with($target, 'new:')) {
                $name = substr($target, 4);
                $target = $row['group'] === 'item' ? ($newKinds[$name] ?? null) : ($newCategories[$name] ?? null);
            }
            if (in_array($row['group'], ['item', 'issue'], true) && $target === null) {
                continue;
            }
            QuickTerm::firstOrCreate(['group' => $row['group'], 'target' => $target, 'term' => $row['term']]) ->wasRecentlyCreated && $count['terms']++;
        }
        GuestRequest::kinds()->refresh();

        return $count;
    }
}
