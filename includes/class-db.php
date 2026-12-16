<?php
defined('ABSPATH') || exit;

class APCAI_DB {

    public static function table_topics() {
        global $wpdb;
        return $wpdb->prefix . 'apcai_topics';
    }

    public static function table_logs() {
        global $wpdb;
        return $wpdb->prefix . 'apcai_generation_logs';
    }

    /**
     * Penulisan log terpusat (v1.6.1).
     * Previous code hanya menulis log saat sukses, sehingga kegagalan generate tag
     * tidak pernah terlihat di tabel log. Semua jalur wajib memakai helper ini.
     *
     * @param string $action_type  Contoh: tag_copywriting, scheduled_post.
     * @param string $status       success|failed|skipped.
     * @param string $message      Pesan siap tampil (boleh mengandung HTML ter-escape).
     * @param array  $context      Data tambahan (provider, error_code, attempt, next_retry_at).
     */
    public static function log($action_type, $status, $message, array $context = []) {
        global $wpdb;
        $data = $context ? wp_json_encode($context) : null;
        return $wpdb->insert(self::table_logs(), [
            'action_type' => $action_type,
            'status'      => $status,
            'message'     => $message,
            'data'        => $data,
            'created_at'  => current_time('mysql'),
        ]);
    }

    public static function table_posts_meta() {
        global $wpdb;
        return $wpdb->prefix . 'apcai_post_relations';
    }

    public static function table_landing_pages() {
        global $wpdb;
        return $wpdb->prefix . 'apcai_landing_pages';
    }

    /**
     * Migrasi pengaturan sekali jalan saat plugin diperbarui ke v1.6.0+.
     * - Mengaktifkan mode AI kombinasi Gemini + 9Router (auto-failover dua arah).
     * - Menambahkan saklar penambahan tag otomatis (default NONAKTIF).
     */
    public static function maybe_upgrade_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 2) {
            return;
        }

        $settings = get_option('apcai_settings', []);
        if (is_array($settings) && !empty($settings)) {
            $changed = false;

            // Jika sebelumnya memakai Gemini Direct, pindahkan nama model Gemini ke field Gemini khusus,
            // lalu isi field model utama (9Router) dengan default gateway agar failover dua arah valid.
            if (($settings['ai_provider'] ?? '') === 'gemini') {
                $old_writer  = trim((string) ($settings['model_writer'] ?? ''));
                $old_planner = trim((string) ($settings['model_planner'] ?? ''));

                if ($old_writer !== '' && preg_match('/^(?:google\/)?gemini-/i', $old_writer)) {
                    if (empty($settings['gemini_model_writer'])) {
                        $settings['gemini_model_writer'] = $old_writer;
                    }
                    $settings['model_writer'] = 'openai/gpt-4o';
                    $changed = true;
                }
                if ($old_planner !== '' && preg_match('/^(?:google\/)?gemini-/i', $old_planner)) {
                    if (empty($settings['gemini_model_planner'])) {
                        $settings['gemini_model_planner'] = $old_planner;
                    }
                    $settings['model_planner'] = 'openai/gpt-4o-mini';
                    $changed = true;
                }
            }

            if (empty($settings['gemini_model_writer'])) {
                $settings['gemini_model_writer'] = 'gemini-2.0-flash';
                $changed = true;
            }
            if (empty($settings['gemini_model_planner'])) {
                $settings['gemini_model_planner'] = 'gemini-2.5-flash';
                $changed = true;
            }

            // Aktifkan mode kombinasi Gemini + 9Router sekali jalan pada update ini
            if (($settings['ai_provider'] ?? '') !== 'hybrid') {
                $settings['ai_provider'] = 'hybrid';
                $changed = true;
            }

            // Saklar penambahan tag otomatis: default NONAKTIF untuk mencegah ledakan tag
            if (!array_key_exists('enable_auto_tags', $settings)) {
                $settings['enable_auto_tags'] = '0';
                $changed = true;
            }

            if ($changed) {
                update_option('apcai_settings', $settings);
            }
        }

        update_option('apcai_settings_schema', 2);
    }

    /**
     * Migrasi v1.6.1 (schema 3): error handling & resilience.
     * - Default timeout request AI 60 detik (dulu hardcode 180).
     * - Bersihkan penanda error permanen lama supaya user bisa mencoba lagi
     *   setelah mengubah model/key. Tidak menyentuh pilihan provider atau model.
     */
    public static function maybe_upgrade_resilience_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 3) {
            return;
        }

        $settings = get_option('apcai_settings', []);
        if (is_array($settings)) {
            if (!isset($settings['ai_request_timeout'])) {
                $settings['ai_request_timeout'] = 60;
                update_option('apcai_settings', $settings);
            }
        }

        // Hapus flag error permanen dari sesi sebelumnya; diagnose ulang dengan kredensial/model baru.
        if (class_exists('APCAI_AI_Client')) {
            APCAI_AI_Client::clear_permanent_error();
        }

        update_option('apcai_settings_schema', 3);
    }

    /**
     * Migrasi v1.6.4 (schema 4): tambah daftar model fallback kosong.
     * Tidak mengubah model utama / provider / toggle apa pun yang dipilih user.
     */
    public static function maybe_upgrade_model_fallback_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 4) {
            return;
        }

        $settings = get_option('apcai_settings', []);
        if (is_array($settings)) {
            $changed = false;
            foreach (['model_writer_fallback', 'model_planner_fallback'] as $key) {
                if (!array_key_exists($key, $settings)) {
                    $settings[$key] = '';
                    $changed = true;
                }
            }
            if (!array_key_exists('ai_min_words', $settings)) {
                $settings['ai_min_words'] = 300;
                $changed = true;
            }
            // Mode lama memakai model 404; pastikan ada fallback sehat di daftar.
            if (($settings['model_writer'] ?? '') === 'antigravity/gemini-3.8-flash'
                && !str_contains((string) ($settings['model_writer_fallback'] ?? ''), 'openai/gpt-4o')) {
                $existing = trim((string) ($settings['model_writer_fallback'] ?? ''));
                $settings['model_writer_fallback'] = $existing === ''
                    ? 'openai/gpt-4o, google/gemini-2.5-pro'
                    : 'openai/gpt-4o, ' . $existing;
                $changed = true;
            }
            if (($settings['model_planner'] ?? '') === 'antigravity/gemini-3.8-flash'
                && !str_contains((string) ($settings['model_planner_fallback'] ?? ''), 'openai/gpt-4o-mini')) {
                $existing = trim((string) ($settings['model_planner_fallback'] ?? ''));
                $settings['model_planner_fallback'] = $existing === ''
                    ? 'openai/gpt-4o-mini, google/gemini-2.5-flash'
                    : 'openai/gpt-4o-mini, ' . $existing;
                $changed = true;
            }
            if ($changed) {
                update_option('apcai_settings', $settings);
            }
        }

        update_option('apcai_settings_schema', 4);
    }

    /**
     * Migrasi v1.6.5 (schema 5):
     * - Quality gate 300 kata dimatikan default (0). Respons 200 apa pun diterima.
     *   Jika user tidak pernah mengubah ai_min_words secara manual, nilai 300 dari
     *   v1.6.4 diturunkan ke 0. Penanda ai_min_words_custom menjaga pilihan manual.
     */
    public static function maybe_upgrade_adaptive_model_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 5) {
            return;
        }

        $settings = get_option('apcai_settings', []);
        if (is_array($settings)) {
            if (empty($settings['ai_min_words_custom']) && (int) ($settings['ai_min_words'] ?? 0) === 300) {
                $settings['ai_min_words'] = 0;
            }
            if (!array_key_exists('ai_model_scores', $settings)) {
                $settings['ai_model_scores'] = [];
            }
            update_option('apcai_settings', $settings);
        }

        update_option('apcai_settings_schema', 5);
    }

    /** v1.6.6: schema marker untuk fitur coverage entity/semantic. Tidak mengubah setting user. */
    public static function maybe_upgrade_keyword_coverage_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 6) {
            return;
        }
        update_option('apcai_settings_schema', 6);
    }

    /** v1.6.7: tambah field alias brand (default kosong). Tidak mengubah nama resmi/user. */
    public static function maybe_upgrade_brand_aliases_settings() {
        $schema = (int) get_option('apcai_settings_schema', 0);
        if ($schema >= 7) {
            return;
        }
        $settings = get_option('apcai_settings', []);
        if (is_array($settings) && !array_key_exists('brand_aliases', $settings)) {
            $settings['brand_aliases'] = '';
            update_option('apcai_settings', $settings);
        }
        update_option('apcai_settings_schema', 7);
    }

    public static function install() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // 1. Tabel Topik Konten (Ditambah category_id & funnel_stage)
        $t_topics = self::table_topics();
        $sql_topics = "CREATE TABLE $t_topics (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            category_id bigint(20) unsigned DEFAULT 1,
            funnel_stage varchar(20) DEFAULT 'tofu',
            title varchar(255) NOT NULL,
            primary_keyword varchar(255) DEFAULT '',
            intent varchar(50) DEFAULT 'informational',
            angle text DEFAULT NULL,
            status varchar(20) DEFAULT 'idea',
            source varchar(50) DEFAULT 'ai_brainstorm',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY category_id (category_id),
            KEY funnel_stage (funnel_stage),
            KEY status (status)
        ) $charset_collate;";

        // 2. Tabel Relasi Post Multi-Bahasa & Metadata
        $t_relations = self::table_posts_meta();
        $sql_relations = "CREATE TABLE $t_relations (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            category_id bigint(20) unsigned DEFAULT 1,
            funnel_stage varchar(20) DEFAULT 'tofu',
            translation_of bigint(20) unsigned DEFAULT 0,
            language varchar(10) NOT NULL DEFAULT 'id',
            topic_id bigint(20) unsigned DEFAULT 0,
            seo_title varchar(255) DEFAULT '',
            seo_description text DEFAULT NULL,
            keywords text DEFAULT NULL,
            word_count int(11) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY post_lang (post_id),
            KEY category_id (category_id),
            KEY funnel_stage (funnel_stage),
            KEY translation_of (translation_of),
            KEY language (language)
        ) $charset_collate;";

        // 3. Tabel Target Landing Page (Money Page / Silo Anchor Hub)
        $t_landing = self::table_landing_pages();
        $sql_landing = "CREATE TABLE $t_landing (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            category_id bigint(20) unsigned NOT NULL,
            page_title varchar(255) DEFAULT '',
            page_url text NOT NULL,
            anchor_keywords text NOT NULL,
            cta_button_text varchar(100) DEFAULT 'Kunjungi Halaman Resmi',
            status varchar(20) DEFAULT 'active',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY category_id (category_id),
            KEY status (status)
        ) $charset_collate;";

        // 4. Tabel Log Eksekusi & Riwayat AI
        $t_logs = self::table_logs();
        $sql_logs = "CREATE TABLE $t_logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            action_type varchar(50) NOT NULL,
            status varchar(20) NOT NULL,
            message text DEFAULT NULL,
            data longtext DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY status (status),
            KEY action_type (action_type)
        ) $charset_collate;";

        dbDelta($sql_topics);
        dbDelta($sql_relations);
        dbDelta($sql_landing);
        dbDelta($sql_logs);

        // Default plugin options jika belum ada
        if (!get_option('apcai_settings')) {
            $default_settings = [
                'ai_provider'         => 'hybrid',
                'gemini_api_key'      => '',
                'gemini_model_writer' => 'gemini-2.0-flash',
                'gemini_model_planner'=> 'gemini-2.5-flash',
                'ninerouter_url'      => 'https://api.9router.com',
                'ninerouter_key'      => '',
                'model_writer'        => 'openai/gpt-4o',
                'model_planner'       => 'openai/gpt-4o-mini',
                'model_writer_fallback'  => '',
                'model_planner_fallback' => '',
                'ai_request_timeout'  => 60,
                'ai_min_words'        => 0,
                'enable_auto_tags'    => '0',
                'lang_mode'           => 'dual',
                'default_lang'        => 'id',
                'keyword_prompt'      => "Ekstrak dan kembangkan kata kunci entitas SEO:\n1. Target kata kunci utama (Primary Keyword)\n2. 5-8 Entity keywords (LSI / semantic terms) yang relevan\n3. Klasifikasi search intent pengunjung",
                'content_prompt'      => "Tulis artikel dengan gaya bahasa jurnalis atau praktisi profesional manusia (100% natural, bebas klise robot AI, minimal 800-1200 kata).\n- HINDARI pembuka klise seperti 'Di era digital yang serba cepat...'\n- HINDARI sub-judul 'Kesimpulan', ganti dengan langkah aksi praktis\n- JANGAN gunakan garis mendatar (---)\n- Sub-heading jelas (H2, H3) dengan studi kasus/contoh konkret\n- Sisipkan Call To Action (CTA) secara persuasif dan mengalir\n- Optimasi kaidah Google Helpful Content & E-E-A-T",
                'cta_type'            => 'whatsapp',
                'cta_text'            => 'Hubungi Kami via WhatsApp',
                'cta_target'          => '',
                'cta_instruction'     => 'Arahkan pembaca yang membutuhkan bantuan / konsultasi / promo khusus untuk menghubungi via WhatsApp atau klik tautan penawaran resmi. Berikan kalimat pengantar yang persuasif di tengah artikel dan kalimat penutup yang kuat di akhir artikel.',
                'niche'               => 'Teknologi Informasi, Software & Web Development',
                'brand_voice'         => 'Otoritatif, Solutif, Informatif, Profesional',
                'audience'            => 'Pebisnis, Developer, Praktisi IT, Pemilik Website',
                'site_name'           => get_bloginfo('name'),
                'brand_aliases'       => '',
                'schedule_enabled'    => 0,
                'posts_per_day'       => 2,
                'schedule_type'       => 'random',
                'fixed_hours'         => '08:00, 13:00, 19:00',
                'post_status'         => 'publish',
                'post_author'         => 1,
                'category_mode'       => 'rotate', // 'rotate' across all categories, or 'specific'
                'target_categories'   => [],
                'enable_internal_links' => 1,
                'github_repo'         => 'marzuki46/Auto-Post-Content',
                'github_token'        => '',
            ];
            update_option('apcai_settings', $default_settings);
        }
    }
}
