<?php
defined('ABSPATH') || exit;

class APCAI_Scheduler {

    const CRON_HOOK_DAILY       = 'apcai_cron_daily_planner';
    const CRON_HOOK_EXECUTE     = 'apcai_cron_post_executor';
    const CRON_HOOK_TAG_EXECUTE = 'apcai_cron_tag_executor';

    public static function init() {
        add_filter('cron_schedules', [__CLASS__, 'add_cron_intervals']);

        add_action(self::CRON_HOOK_DAILY, [__CLASS__, 'run_daily_planner']);
        add_action(self::CRON_HOOK_EXECUTE, [__CLASS__, 'run_scheduled_posting']);
        add_action(self::CRON_HOOK_TAG_EXECUTE, ['APCAI_Tag_Manager', 'run_scheduled_tag_posting']);

        // Pastikan daily planner cron terdaftar
        if (!wp_next_scheduled(self::CRON_HOOK_DAILY)) {
            wp_schedule_event(time(), 'daily', self::CRON_HOOK_DAILY);
        }

        // Pastikan executor cron selalu aktif jika setting penjadwalan diaktifkan
        $settings = get_option('apcai_settings', []);
        $enabled = $settings['schedule_enabled'] ?? '0';
        if (!empty($enabled) && $enabled !== '0' && $enabled !== 0) {
            if (!wp_next_scheduled(self::CRON_HOOK_EXECUTE)) {
                wp_schedule_event(time() + 60, 'apcai_ten_minutes', self::CRON_HOOK_EXECUTE);
            }
        }

        // Pastikan dedicated tag executor cron aktif jika tag schedule diaktifkan
        if (!empty($settings['tag_schedule_enabled']) && class_exists('APCAI_Tag_Manager')) {
            APCAI_Tag_Manager::sync_tag_schedule();
        }
    }

    public static function add_cron_intervals($schedules) {
        $schedules['apcai_ten_minutes'] = [
            'interval' => 600,
            'display'  => __('Setiap 10 Menit (Auto Post Content)', 'auto-post-content'),
        ];
        return $schedules;
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CRON_HOOK_DAILY);
        wp_clear_scheduled_hook(self::CRON_HOOK_EXECUTE);
        wp_clear_scheduled_hook(self::CRON_HOOK_TAG_EXECUTE);
    }

    public static function sync_schedule() {
        $settings = get_option('apcai_settings', []);
        wp_clear_scheduled_hook(self::CRON_HOOK_EXECUTE);

        $enabled = $settings['schedule_enabled'] ?? '0';
        if (empty($enabled) || $enabled === '0' || $enabled === 0) {
            update_option('apcai_scheduled_slots_today', []);
            return;
        }

        $posts_per_day = max(1, min(24, (int)($settings['posts_per_day'] ?? 2)));
        $type = $settings['schedule_type'] ?? 'random';

        $timestamps = [];
        $now = current_time('timestamp');
        $today_start = strtotime('today midnight', $now);

        if ($type === 'fixed') {
            $hours_raw = explode(',', $settings['fixed_hours'] ?? '08:00, 13:00, 19:00');
            foreach ($hours_raw as $h_str) {
                $h_str = trim($h_str);
                if (empty($h_str)) continue;
                $t = strtotime($h_str, $today_start);
                if ($t > $now) {
                    $timestamps[] = $t;
                }
            }
        } else {
            $start_hour = 7;
            $end_hour = 22;
            $total_minutes = ($end_hour - $start_hour) * 60;
            $step = floor($total_minutes / $posts_per_day);

            for ($i = 0; $i < $posts_per_day; $i++) {
                $base_offset = $i * $step;
                $jitter = rand(0, max(5, $step - 10));
                $minute_offset = $base_offset + $jitter;
                
                $slot_time = $today_start + ($start_hour * 3600) + ($minute_offset * 60);
                if ($slot_time > $now) {
                    $timestamps[] = $slot_time;
                }
            }

            // Jika semua slot hari ini sudah terlewat karena scheduler baru diaktifkan sore/malam,
            // buatkan minimal 1 slot segera dalam 5-15 menit ke depan agar hari ini tidak kosong
            if (empty($timestamps)) {
                $timestamps[] = $now + rand(300, 900);
            }
        }

        sort($timestamps);
        update_option('apcai_scheduled_slots_today', $timestamps);
        update_option('apcai_slots_generated_date', date_i18n('Y-m-d', $now));

        // Daftarkan event cron 10 menitan
        wp_schedule_event(time() + 60, 'apcai_ten_minutes', self::CRON_HOOK_EXECUTE);
    }

    public static function run_daily_planner() {
        global $wpdb;
        $settings = get_option('apcai_settings', []);
        $table_topics = APCAI_DB::table_topics();
        $unread_count = (int)$wpdb->get_var("SELECT COUNT(*) FROM $table_topics WHERE status = 'idea'");

        // Jika auto research diaktifkan dan stok topik menipis (< 5), otomatis riset topik baru
        $auto_research = $settings['auto_research_topics'] ?? '1';
        $research_count = max(3, min(20, (int)($settings['auto_research_count'] ?? 5)));

        if ($auto_research === '1' && $unread_count < 5) {
            $categories = get_categories(['hide_empty' => false]);
            if (!empty($categories)) {
                $target_cat = $categories[array_rand($categories)]->term_id;
                APCAI_Generator::brainstorm_topics($research_count, $target_cat);
            }
        }

        self::sync_schedule();
    }

    public static function run_scheduled_posting() {
        $settings = get_option('apcai_settings', []);
        $enabled = $settings['schedule_enabled'] ?? '0';
        if (empty($enabled) || $enabled === '0' || $enabled === 0) {
            return;
        }

        $now = current_time('timestamp');
        $today_date = date_i18n('Y-m-d', $now);
        $last_generated_date = get_option('apcai_slots_generated_date', '');
        $slots = get_option('apcai_scheduled_slots_today', []);
        if (!is_array($slots)) {
            $slots = [];
        }

        // Jadwalkan ulang HANYA saat hari berganti.
        // Slot kosong berarti kuota hari ini sudah terpakai; dulu kondisi ini memicu
        // sync_schedule() terus-menerus sehingga terbit 1 artikel setiap 10-15 menit.
        if ($last_generated_date !== $today_date) {
            self::sync_schedule();
            $slots = get_option('apcai_scheduled_slots_today', []);
            if (!is_array($slots)) {
                $slots = [];
            }
        }

        if (empty($slots)) {
            // v1.6.1: dulu plugin diam total tanpa log kalau sync_schedule() dipanggil
            // setelah semua jam aktif terlewat (mis. pergantian bulan/hari). Sekarang
            // catat alasannya sekali per hari agar terlihat di tabel log.
            $notice_key = 'apcai_empty_slots_notice_' . $today_date;
            if (!get_transient($notice_key)) {
                APCAI_DB::log('scheduled_post', 'skipped', 'Tidak ada slot tersisa hari ini (jam aktif sudah terlewat). Jadwal dibuat ulang otomatis besok pagi. Jika ini terjadi terus-menerus, periksa timezone WP dan jadwal cron server.', [
                    'reason' => 'empty_slots_after_sync',
                    'date'   => $today_date,
                ]);
                set_transient($notice_key, 1, 12 * HOUR_IN_SECONDS);
            }
            return;
        }

        // Backstop kuota harian: jangan pernah melebihi posts_per_day meskipun data slot
        // tidak sinkron (mis. option terhapus, timezone berubah, atau plugin lain mengubah option).
        global $wpdb;
        $table_logs    = APCAI_DB::table_logs();
        $posts_per_day = max(1, min(24, (int) ($settings['posts_per_day'] ?? 2)));
        $next_date     = date_i18n('Y-m-d', strtotime($today_date . ' +1 day'));
        $done_today    = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_logs WHERE action_type = 'scheduled_post' AND status = 'success' AND created_at >= %s AND created_at < %s",
            $today_date . ' 00:00:00',
            $next_date . ' 00:00:00'
        ));
        if ($done_today >= $posts_per_day) {
            return;
        }

        $due_slots = [];
        $remaining_slots = [];

        foreach ($slots as $timestamp) {
            if ($timestamp <= $now) {
                $due_slots[] = $timestamp;
            } else {
                $remaining_slots[] = $timestamp;
            }
        }

        if (empty($due_slots)) {
            return;
        }

        // Slot yang baru jatuh tempo dipindah ke antrean retry, bukan dihapus.
        // Jika eksekusi gagal, slot dikembalikan dengan next_retry_at (maks 3x).
        $retry_queue = get_option('apcai_post_retry_queue', []);
        if (!is_array($retry_queue)) {
            $retry_queue = [];
        }
        foreach ($due_slots as $ts) {
            // Hindari duplikat jika tick berikutnya masih membawa timestamp yang sama.
            $exists = false;
            foreach ($retry_queue as $queued) {
                if ((int) ($queued['ts'] ?? 0) === (int) $ts) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $retry_queue[] = ['ts' => $ts, 'attempt' => 0, 'next_retry_at' => 0];
            }
        }
        update_option('apcai_scheduled_slots_today', $remaining_slots);
        update_option('apcai_post_retry_queue', $retry_queue);

        // Proses maksimal 1 job per tick (termasuk dari antrean retry).
        $job = self::claim_retry_job($now);
        $ok = self::execute_one_post_job();
        self::finish_retry_job($job, $ok, $now);
    }

    /** Ambil 1 job retry yang sudah jatuh tempo, tandai in_progress agar tidak diproses dua kali. */
    private static function claim_retry_job($now) {
        $queue = get_option('apcai_post_retry_queue', []);
        if (!is_array($queue) || empty($queue)) {
            return null;
        }
        foreach ($queue as $i => $job) {
            if (!empty($job['in_progress'])) {
                // Watchdog: proses yang mati sebelum finish tidak boleh mengunci job selamanya.
                if (!empty($job['in_progress_at']) && ($now - (int) $job['in_progress_at']) < 20 * MINUTE_IN_SECONDS) {
                    continue;
                }
            }
            $ready = (int) ($job['next_retry_at'] ?? $job['ts'] ?? 0);
            if ($ready <= $now) {
                $queue[$i]['in_progress']    = 1;
                $queue[$i]['in_progress_at'] = $now;
                update_option('apcai_post_retry_queue', $queue, false);
                return $i;
            }
        }
        return null;
    }

    /** Simpan hasil eksekusi job retry: sukses = hapus, gagal = jadwalkan ulang atau hentikan. */
    private static function finish_retry_job($index, $ok, $now) {
        if ($index === null) {
            return;
        }
        $queue = get_option('apcai_post_retry_queue', []);
        if (!is_array($queue) || !isset($queue[$index])) {
            return;
        }
        if ($ok) {
            unset($queue[$index]);
            update_option('apcai_post_retry_queue', array_values($queue), false);
            return;
        }
        $attempt = (int) ($queue[$index]['attempt'] ?? 0) + 1;
        if ($attempt >= 3) {
            APCAI_DB::log('scheduled_post', 'skipped', 'Slot posting dihentikan setelah 3 kali gagal. Perbaiki koneksi AI/model lalu jalankan Generate Sekarang atau tunggu jadwal besok.', [
                'reason'  => 'max_retries_reached',
                'attempt' => $attempt,
            ]);
            unset($queue[$index]);
            update_option('apcai_post_retry_queue', array_values($queue), false);
            return;
        }
        $queue[$index]['attempt']        = $attempt;
        $queue[$index]['in_progress']    = 0;
        unset($queue[$index]['in_progress_at']);
        $queue[$index]['next_retry_at']  = $now + (5 * MINUTE_IN_SECONDS * $attempt); // backoff 5, 10 menit
        update_option('apcai_post_retry_queue', $queue, false);
    }

    /**
     * Eksekusi 1 Posting: Rotasi Kategori, Ambil Funneling, Injeksi Landing Page Link
     */
    public static function execute_one_post_job() {
        @set_time_limit(300);
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }

        // Kunci proses: WP-Cron tidak punya locking, jadi dua tick yang berdekatan bisa
        // menulis artikel ganda untuk satu slot. Lock dilepas otomatis di akhir request.
        $lock_key = 'apcai_post_job_lock';
        if (!add_option($lock_key, time(), '', 'no')) {
            $locked_at = (int) get_option($lock_key, 0);
            if ($locked_at > 0 && (time() - $locked_at) < 20 * MINUTE_IN_SECONDS) {
                return false; // masih ada proses lain yang mengerjakan job ini
            }
            update_option($lock_key, time(), false); // lock basi, ambil alih
        }
        add_action('shutdown', static function () use ($lock_key) {
            delete_option($lock_key);
        });

        global $wpdb;
        $settings = get_option('apcai_settings', []);
        $table_topics = APCAI_DB::table_topics();
        $table_logs   = APCAI_DB::table_logs();

        // 1. Tentukan Kategori & Funnel Prioritas
        $categories = get_categories(['hide_empty' => false]);
        $target_cat_id = 1;
        if (!empty($categories)) {
            $cat_ids = wp_list_pluck($categories, 'term_id');
            $t_rel = APCAI_DB::table_posts_meta();
            // Kategori dengan jumlah post paling sedikit
            $least_cat = $wpdb->get_row("SELECT category_id, COUNT(*) as cnt FROM $t_rel GROUP BY category_id ORDER BY cnt ASC LIMIT 1");
            if ($least_cat && in_array((int)$least_cat->category_id, $cat_ids)) {
                $target_cat_id = (int)$least_cat->category_id;
            } else {
                $target_cat_id = $categories[array_rand($categories)]->term_id;
            }
        }

        // Tentukan Funnel Stage yang paling minim kontennya (rotasi TOFU, MOFU, BOFU alami)
        $t_rel = APCAI_DB::table_posts_meta();
        $funnel_counts = $wpdb->get_results(
            $wpdb->prepare("SELECT funnel_stage, COUNT(*) as cnt FROM $t_rel WHERE category_id = %d GROUP BY funnel_stage", $target_cat_id),
            OBJECT_K
        );
        $funnel_stages = ['tofu', 'mofu', 'bofu'];
        $target_funnel = 'tofu';
        $min_count = 999999;
        foreach ($funnel_stages as $stage) {
            $cnt = isset($funnel_counts[$stage]) ? (int)$funnel_counts[$stage]->cnt : 0;
            if ($cnt < $min_count) {
                $min_count = $cnt;
                $target_funnel = $stage;
            }
        }

        // 2. Ambil 1 topik 'idea' dari kategori & funnel tersebut
        $topic = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_topics WHERE status = 'idea' AND category_id = %d AND funnel_stage = %s ORDER BY id ASC LIMIT 1",
            $target_cat_id,
            $target_funnel
        ));

        // Jika tidak ada di funnel itu, cari topik idea manapun di kategori target
        if (!$topic) {
            $topic = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $table_topics WHERE status = 'idea' AND category_id = %d ORDER BY id ASC LIMIT 1",
                $target_cat_id
            ));
        }

        // Jika tidak ada di kategori itu, ambil topik idea manapun yang tersisa di database
        if (!$topic) {
            $topic = $wpdb->get_row("SELECT * FROM $table_topics WHERE status = 'idea' ORDER BY id ASC LIMIT 1");
        }

        // Inisiatif Mandiri: Jika Bank Topik KOSONG, sistem otomatis riset topik baru sesuai Kategori & Funnel yang kurang!
        if (!$topic) {
            $research_count = max(3, min(20, (int)($settings['auto_research_count'] ?? 5)));
            $bs = APCAI_Generator::brainstorm_topics($research_count, $target_cat_id, $target_funnel);
            if (!is_wp_error($bs) && !empty($bs['created']) && $bs['created'] > 0) {
                $topic = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM $table_topics WHERE status = 'idea' AND category_id = %d ORDER BY id DESC LIMIT 1",
                    $target_cat_id
                ));
            }
        }

        if (!$topic) {
            APCAI_DB::log('scheduled_post', 'failed', 'Bank topik kosong dan AI gagal meng-generate topik inisiatif mandiri.', [
                'reason' => 'no_topic',
            ]);
            return false;
        }

        // Tandai sementara sebagai processing
        $wpdb->update($table_topics, ['status' => 'processing', 'updated_at' => current_time('mysql')], ['id' => $topic->id]);

        $default_lang = $settings['default_lang'] ?? 'id';
        $lang_mode    = $settings['lang_mode'] ?? 'dual';
        $cat_id       = $topic->category_id ?: $target_cat_id;
        $funnel_stage = $topic->funnel_stage ?: 'tofu';

        // 3. Generate Primary Content (Silo + Landing Page Link Otomatis)
        $primary_res = APCAI_Generator::generate_primary_content($topic->title, $cat_id, $funnel_stage, [
            'primary_lang' => $default_lang,
        ]);

        if (is_wp_error($primary_res)) {
            // Kembalikan status topik ke idea agar tidak hangus
            $wpdb->update($table_topics, ['status' => 'idea', 'updated_at' => current_time('mysql')], ['id' => $topic->id]);
            APCAI_DB::log('scheduled_post', 'failed', 'Gagal generate primary content: ' . $primary_res->get_error_message(), [
                'reason'     => 'primary_content_failed',
                'error_code' => $primary_res->get_error_code(),
                'topic_id'   => $topic->id,
            ]);
            return false;
        }

        // 4. Simpan Primary Post
        $post_id_primary = APCAI_Generator::save_article($primary_res, $default_lang, 0, $topic->id, '', $cat_id, $funnel_stage);

        if (is_wp_error($post_id_primary)) {
            $wpdb->update($table_topics, ['status' => 'idea', 'updated_at' => current_time('mysql')], ['id' => $topic->id]);
            APCAI_DB::log('scheduled_post', 'failed', 'Gagal simpan primary post: ' . $post_id_primary->get_error_message(), [
                'reason'     => 'save_post_failed',
                'error_code' => $post_id_primary->get_error_code(),
                'topic_id'   => $topic->id,
            ]);
            return false;
        }

        // Sukses tersimpan: tandai used
        $wpdb->update($table_topics, ['status' => 'used', 'updated_at' => current_time('mysql')], ['id' => $topic->id]);

        $secondary_post_id = 0;

        // 5. Multi-Language Adaptation Mode (Single / Dual / Tri)
        $adapted_ids = [];

        if ($lang_mode === 'dual' || $lang_mode === 'tri') {
            $all_langs = ['id', 'ms', 'en'];
            $target_langs = [];

            if ($lang_mode === 'tri') {
                // Rilis 3 bahasa sekaligus (bahasa utama + 2 bahasa pelengkap)
                $target_langs = array_values(array_diff($all_langs, [$default_lang]));
            } else {
                // Mode 2 Bahasa (Dual)
                $sec_pref = $settings['secondary_lang'] ?? (($default_lang === 'id') ? 'en' : 'id');
                if ($sec_pref === $default_lang) {
                    $available = array_values(array_diff($all_langs, [$default_lang]));
                    $sec_pref = $available[0] ?? 'en';
                }
                $target_langs = [$sec_pref];
            }

            foreach ($target_langs as $t_lang) {
                $adapt_res = APCAI_Generator::generate_adaptation(
                    $t_lang,
                    $primary_res['title'] ?? $topic->title,
                    $primary_res['content_md'] ?? '',
                    $primary_res['excerpt'] ?? '',
                    $primary_res['keywords'] ?? []
                );

                if (!is_wp_error($adapt_res)) {
                    $sec_id = APCAI_Generator::save_article($adapt_res, $t_lang, $post_id_primary, $topic->id, '', $cat_id, $funnel_stage);
                    if (!is_wp_error($sec_id)) {
                        $adapted_ids[$t_lang] = $sec_id;
                    }
                }
            }
        }

        $secondary_post_id = !empty($adapted_ids) ? reset($adapted_ids) : 0;
        $adapted_summary = !empty($adapted_ids) ? ' & Adaptasi [' . implode(', ', array_map(fn($k, $v) => strtoupper($k) . " #{$v}", array_keys($adapted_ids), $adapted_ids)) . ']' : '';

        $primary_url = get_permalink($post_id_primary);
        $primary_link_html = (!empty($primary_url) && !is_wp_error($primary_url)) ? " • <a href='" . esc_url($primary_url) . "' target='_blank' style='color:#2563eb;text-decoration:underline;'>View Post &rarr;</a>" : '';
        $edit_url = get_edit_post_link($post_id_primary);
        $edit_link_html = !empty($edit_url) ? " • <a href='" . esc_url($edit_url) . "' target='_blank' style='color:#64748b;text-decoration:underline;'>Edit &rarr;</a>" : '';

        // Catat Log Sukses
        $wpdb->insert($table_logs, [
            'action_type' => 'scheduled_post',
            'status'      => 'success',
            'message'     => "Published article #{$post_id_primary}: <strong>" . esc_html($primary_res['title'] ?? $topic->title) . "</strong> (Lang: " . strtoupper($default_lang) . " | Category #{$cat_id} | Funnel: " . strtoupper($funnel_stage) . "){$primary_link_html}{$edit_link_html}" . $adapted_summary,
            'data'        => wp_json_encode([
                'topic_id'         => $topic->id,
                'topic_title'      => $topic->title,
                'category_id'      => $cat_id,
                'funnel_stage'     => $funnel_stage,
                'primary_post_id'  => $post_id_primary,
                'adapted_posts'    => $adapted_ids,
                'title'            => $primary_res['title'] ?? '',
            ]),
            'created_at'  => current_time('mysql'),
        ]);

        // Auto-Generate Tag Copywriting HANYA jika mode eksekusi adalah 'with_post'
        // Jika mode eksekusi 'hourly_jitter', scheduler tag berjalan mandiri via CRON_HOOK_TAG_EXECUTE
        if (class_exists('APCAI_Tag_Manager')) {
            $tag_mode = $settings['tag_schedule_execution_mode'] ?? 'with_post';
            if ($tag_mode === 'with_post') {
                APCAI_Tag_Manager::cron_step_tag_generator();
            }
        }

        return true;
    }
}
