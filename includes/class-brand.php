<?php
defined('ABSPATH') || exit;

/**
 * Helper pengelolaan alias brand (v1.6.7).
 *
 * Setting: brand_aliases → "Tokopedia, Tokped, Toko Ijo, Marketplace Hijau"
 * (boleh dipisah koma atau pipe "|"). Nama resmi tetap di-setting site_name.
 *
 * Tujuan: penyebutan brand di konten bervariasi secara alami (1-3 alias per
 * artikel), menghindari pengulangan nama yang sama berlebihan. Daftar alias
 * sendiri tidak dibatasi jumlahnya (v1.6.8).
 */
class APCAI_Brand {

    /** Maksimal alias yang dipilih per artikel. */
    const MAX_PER_CONTENT = 3;

    /** Parse daftar alias dari string setting. */
    public static function parse_aliases($raw): array {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $raw = (string) $raw;
            // Bisa juga menerima format {A|B|C} warisan diskusi.
            $raw = trim($raw, " {}\t\n\r\0\x0B");
            $parts = preg_split('/[,|]+/u', $raw);
        }

        $out = [];
        foreach ((array) $parts as $part) {
            $alias = trim((string) $part);
            $alias = preg_replace('/\s+/u', ' ', $alias);
            // v1.6.8: daftar alias TIDAK dibatasi jumlahnya.
            // Batas hanya berlaku pada pemakaian per artikel (MAX_PER_CONTENT).
            if ($alias !== '' && !in_array($alias, $out, true)) {
                $out[] = $alias;
            }
        }
        return $out;
    }

    /** Ambil alias dari settings WP. */
    public static function get_aliases(): array {
        $settings = get_option('apcai_settings', []);
        return self::parse_aliases($settings['brand_aliases'] ?? '');
    }

    /**
     * Pilih 1-3 alias secara acak untuk satu konten.
     * Nama resmi (site_name) TIDAK dimasukkan ke daftar pilihan agar tidak dobel.
     */
    public static function pick_for_content(?int $seed = null): array {
        $aliases = self::get_aliases();
        if (empty($aliases)) {
            return [];
        }
        if ($seed !== null) {
            mt_srand($seed);
        }
        shuffle($aliases);
        if ($seed !== null) {
            mt_srand();
        }
        return array_slice($aliases, 0, min(self::MAX_PER_CONTENT, count($aliases)));
    }

    /** Pilih satu alias untuk anchor link (bisa dipanggil per artikel). */
    public static function pick_anchor(?int $seed = null): string {
        $picked = self::pick_for_content($seed);
        return $picked[0] ?? '';
    }

    /**
     * Blok instruksi untuk disuntik ke system prompt.
     * $official = nama resmi dari site_name.
     */
    public static function prompt_block(string $official, ?int $seed = null): string {
        $aliases = self::pick_for_content($seed);
        if (empty($aliases)) {
            return '';
        }

        $list = implode(', ', array_map(static fn($a) => '"' . $a . '"', $aliases));
        $anchor = $aliases[0];

        return "\nATURAN VARIASI NAMA BRAND (WAJIB):\n" .
            "- Nama resmi brand adalah \"{$official}\". Selain itu, brand ini juga dikenal dengan alias-alias berikut: {$list}.\n" .
            "- Sebutkan 1-3 alias di atas secara bergiliran dan alami di dalam teks (bukan semua sekaligus, bukan di satu paragraf). Gunakan yang paling pas dengan konteks kalimat.\n" .
            "- JANGAN mengulang nama resmi \"{$official}\" lebih dari 1 kali di artikel jika alias tersedia.\n" .
            "- Untuk link ke homepage, anchor text BOLEH memakai alias, misalnya [{$anchor}](homepage). Variasikan anchor antar artikel.\n" .
            "- Jangan menjelaskan bahwa ini adalah alias; pakai seolah itu nama yang lazim dipakai audiens.\n";
    }
}
