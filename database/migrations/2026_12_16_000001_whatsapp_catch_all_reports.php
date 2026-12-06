<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Kata dari laporan grup yang dulu tidak terbaca ("Repaint wall moldy 1208", "Engg 1110 lepas", "Silend moldy 1213"). */
    private const WALL = ['moldy', 'mold', 'jamur', 'berjamur', 'lembab', 'lembap', 'rembes', 'retak', 'repaint', 'cat ulang', 'cat dinding', 'touch up', 'plester',
        'silicone', 'silikon', 'silend', 'sealant']; // sengaja tanpa "wall" / "dinding": "wall lamp mati" harus tetap Listrik

    private const FURNITURE = ['lepas', 'copot', 'patah', 'longgar', 'goyang', 'loose'];

    public function up(): void
    {
        // Laporan grup yang menyebut kamar tapi tidak terbaca kamus tetap dicatat sebagai kendala "perlu dicek"; yang salah tangkap bisa
        // ditandai "Bukan tugas" (dismissed_at, tidak di-reset saat tarikan ulang).
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->boolean('needs_review')->default(false)->after('guessed');
            $table->timestamp('dismissed_at')->nullable()->after('needs_review');
        });

        $now = now();
        $wall = DB::table('issue_categories')->where('name', 'Dinding & cat')->value('id') ?? DB::table('issue_categories')->insertGetId([
            'name' => 'Dinding & cat', 'sort' => 45, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            'department_id' => DB::table('departments')->where('name', 'like', 'Engineering%')->orderBy('id')->value('id'),
        ]);
        $furniture = DB::table('issue_categories')->where('name', 'Perabot')->value('id');
        $rows = [];
        foreach ([[$wall, self::WALL], [$furniture, self::FURNITURE]] as [$id, $terms]) {
            foreach ($id ? $terms : [] as $term) {
                $rows[] = ['group' => 'issue', 'target' => (string) $id, 'term' => $term, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DB::table('quick_terms')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->dropColumn(['needs_review', 'dismissed_at']));
        // Kategori dan kata kamus sengaja dibiarkan (bisa sudah dipakai kendala / diubah Administrator).
    }
};
