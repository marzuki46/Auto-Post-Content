<?php
defined('ABSPATH') || exit;

class APCAI_Generator {

    /**
     * Normalisasi Judul Bahasa Indonesia: Ganti kata 'Panduan' menjadi 'Cara'
     */
    public static function sanitize_indonesian_title(string $text): string {
        $text = trim($text);
        // Ganti "Panduan Lengkap Cara", "Panduan Cara" -> "Cara"
        $text = preg_replace('/\bPanduan\s+(?:Lengkap\s+|Praktis\s+|Mudah\s+)?Cara\b/iu', 'Cara', $text);
        // Ganti "Panduan Lengkap" -> "Cara Lengkap" atau "Cara"
        $text = preg_replace('/\bPanduan\s+Lengkap\b/iu', 'Cara Lengkap', $text);
        $text = preg_replace('/\bPanduan\s+Praktis\b/iu', 'Cara Praktis', $text);
        $text = preg_replace('/\bPanduan\s+Mudah\b/iu', 'Cara Mudah', $text);
        // Ganti kata "Panduan" mandiri menjadi "Cara"
        $text = preg_replace('/\bPanduan\b/iu', 'Cara', $text);
        // Hapus duplikasi kata "Cara Cara" jika ada
        $text = preg_replace('/\bCara\s+Cara\b/iu', 'Cara', $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Riset Topik Baru via AI dengan Tag Kategori & Funneling (TOFU / MOFU / BOFU)
     */
    public static function brainstorm_topics($count = 5, $category_id = 0, $funnel_filter = '') {
        global $wpdb;
        $settings = get_option('apcai_settings', []);
        $table_topics = APCAI_DB::table_topics();

        // Tentukan Kategori Target
        if (empty($category_id)) {
            $categories = get_categories(['hide_empty' => false]);
            if (!empty($categories)) {
                $category_id = $categories[array_rand($categories)]->term_id;
            } else {
                $category_id = 1;
            }
        }
        $cat_obj = get_category($category_id);
        $cat_name = $cat_obj ? $cat_obj->name : 'Umum';

        // Ambil riwayat judul agar tidak duplikat
        $existing_topics = $wpdb->get_col($wpdb->prepare(
            "SELECT title FROM $table_topics WHERE category_id = %d ORDER BY id DESC LIMIT 100",
            $category_id
        ));
        $existing_posts  = $wpdb->get_col($wpdb->prepare(
            "SELECT post_title FROM {$wpdb->posts} p 
             INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id 
             INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id 
             WHERE tt.term_id = %d AND p.post_type = 'post' AND p.post_status != 'trash' 
             ORDER BY p.ID DESC LIMIT 100",
            $category_id
        ));
        $existing = array_unique(array_filter(array_merge($existing_topics, $existing_posts)));
        $existing_text = !empty($existing) ? "- " . implode("\n- ", array_slice($existing, 0, 40)) : "(belum ada)";

        $brand_ctx = [];
        if (!empty($settings['site_name']))   $brand_ctx[] = "Website: " . $settings['site_name'];
        if (!empty($settings['niche']))       $brand_ctx[] = "Niche Utama: " . $settings['niche'];
        $brand_ctx[] = "Fokus Kategori / Sub-Niche: " . $cat_name;
        if (!empty($settings['audience']))    $brand_ctx[] = "Target audience: " . $settings['audience'];
        if (!empty($settings['brand_voice'])) $brand_ctx[] = "Brand voice: " . $settings['brand_voice'];

        // Inject Dynamic Time Context jika Cognitive Engine aktif
        $cognitive_enabled = ($settings['enable_cognitive_engine'] ?? '1') === '1';
        if ($cognitive_enabled && class_exists('APCAI_Agent_Engine')) {
            $time_ctx = APCAI_Agent_Engine::get_time_context();
            $brand_ctx[] = $time_ctx['prompt'];
        }

        // Cek Bahan Pembuatan Konten / Data Perusahaan
        $knowledge_data = trim($settings['knowledge_data'] ?? '');
        $knowledge_date = trim($settings['knowledge_updated_date'] ?? date_i18n('d F Y'));
        $data_instruction = "";

        if (!empty($knowledge_data)) {
            $brand_ctx[] = "DATA & UPDATE INFORMASI TERKINI PERUSAHAAN (Tanggal Update: {$knowledge_date}):\n\"\"\"\n{$knowledge_data}\n\"\"\"";
            $data_instruction = "PRIORITAS SUMBER DATA:
Situs kami memiliki data/informasi terkini di atas (update per {$knowledge_date}).
Prioritaskan merancang ide topik artikel yang mengangkat data update, promo, atau informasi harga tersebut jika relevan dengan kategori '{$cat_name}'.";
        }

        $brand_ctx_str = implode("\n", $brand_ctx);

        $raw_def_lang = $settings['default_lang'] ?? 'id';
        $target_lang = match ($raw_def_lang) {
            'en' => 'English',
            'ms' => 'Bahasa Melayu',
            default => 'Bahasa Indonesia',
        };
        $lang_directive = "";
        if ($raw_def_lang === 'en') {
            $lang_directive = "\nCRITICAL STRICT LANGUAGE DIRECTIVE: Every generated topic title, primary_keyword, intent, and angle MUST BE WRITTEN 100% IN NATIVE ENGLISH. NEVER generate in Indonesian or Malay.";
        } elseif ($raw_def_lang === 'ms') {
            $lang_directive = "\nARAHAN KETAT BAHASA MELAYU: Semua tajuk, kata kunci, dan sudut pandang WAJIB ditulis dalam Bahasa Melayu baku standard.";
        }

        $funnel_instruction = "Distribusikan ide topik ke dalam piramida funneling pemasaran:
- TOFU (Top of Funnel): Masalah awal, edukasi, definisi, cara, tips umum (Informational).
- MOFU (Middle of Funnel): Perbandingan, review, studi kasus, alternatif, rekomendasi solusi terbaik (Commercial).
- BOFU (Bottom of Funnel): Keputusan pembelian, harga, layanan, cara implementasi langsung (Transactional).";

        if (!empty($funnel_filter)) {
            $funnel_instruction = "Hanya fokus buat ide topik pada tahap: " . strtoupper($funnel_filter);
        }

        $system_prompt = "Kamu adalah Master SEO Content Strategist & Media Editor. Kamu menyusun ide judul artikel blog yang ringkas, berbobot, manusiawi, optimal untuk Search Console, dan terstruktur dalam Content Funnel (TOFU/MOFU/BOFU) untuk kategori: {$cat_name}. Tulis output dalam {$target_lang}.{$lang_directive}";

        $user_prompt = "Rancang $count ide artikel blog BARU untuk kategori '{$cat_name}'.

{$brand_ctx_str}

" . (!empty($data_instruction) ? "{$data_instruction}\n\n" : "") . "PEDOMAN STRATEGI FUNNELING:
{$funnel_instruction}

Artikel yang sudah ada di kategori ini (JANGAN ulangi):
{$existing_text}

ALUR RISET KEYWORD & JUDUL (KEYWORD-FIRST):
1. TENTUKAN 'primary_keyword' TERLEBIH DAHULU:
   - Riset frasa kunci pencarian utama (2 - 4 kata) bernilai SEO tinggi yang memiliki volume pencarian riil.
   - Sesuai niche kategori '{$cat_name}' (contoh Otomotif: 'Honda ADV 160', SaaS: 'Page Builder WordPress', Kuliner: 'Resep Daging Sapi', Travel: 'Tempat Wisata Bandung', Finance: 'Investasi Reksa Dana').
   - DILARANG KERAS menggunakan nama brand umum/dealer sebagai primary_keyword. Setiap baris ide WAJIB memiliki primary_keyword yang BERBEDA satu sama lain.
2. BUATKAN 'title' (45 - 65 karakter) YANG MEMUAT 'primary_keyword':
   - Posisi keyword TIDAK HARUS di awal judul; posisikan secara luwes dan alami (bisa di awal, di tengah, atau di akhir judul).
   - Dilarang kata-kata klise AI ('Menyelami', 'Mengupas Tuntas', 'Rombak UI', 'Mesin Konversi', titik dua panjang).
   - Khusus Bahasa Indonesia: Dilarang menggunakan kata 'Panduan', gunakan kata 'Cara' (contoh: 'Cara...', 'Cara Mudah...', 'Cara Memilih...').
3. Tentukan 'funnel_stage' secara presisi: 'tofu', 'mofu', atau 'bofu'.

Balas HANYA dengan JSON array valid tanpa teks pengantar:
[{\"title\": \"string\", \"primary_keyword\": \"string\", \"intent\": \"string\", \"funnel_stage\": \"tofu|mofu|bofu\", \"angle\": \"string\"}]";

        // Fallback jika model planner kosong atau belum terset
        $model = !empty($settings['model_planner']) ? $settings['model_planner'] : (!empty($settings['model_writer']) ? $settings['model_writer'] : 'openai/gpt-4o-mini');
        
        $raw_response = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.7, 'planner');

        if (is_wp_error($raw_response)) {
            return $raw_response;
        }

        $parsed = APCAI_AI_Client::extract_ideas($raw_response);
        if (empty($parsed)) {
            return new WP_Error('parse_failed', 'Gagal membaca format JSON topik dari AI. Respon AI: ' . substr($raw_response, 0, 200));
        }

        $created = 0;
        $total_parsed = count($parsed);
        $duplicate_count = 0;

        foreach ($parsed as $item) {
            if (empty($item['title'])) continue;
            $title = sanitize_text_field($item['title']);
            if ($target_lang === 'Bahasa Indonesia') {
                $title = self::sanitize_indonesian_title($title);
            }
            $keyword = sanitize_text_field($item['primary_keyword'] ?? '');
            
            // Validasi & Proteksi Anti-Duplikasi Keyword Topik
            $brand_clean = strtolower(trim($settings['brand_name'] ?? ''));
            $is_brand_keyword = (!empty($brand_clean) && str_contains(strtolower($keyword), $brand_clean));
            
            if (empty($keyword) || $is_brand_keyword || strlen($keyword) < 3) {
                $keyword = APCAI_SEO_Helper::extract_focus_keyword_from_title($title);
            }
            if (empty($keyword)) {
                $keyword = $title;
            }

            // Pastikan tidak kembar dengan keyword topik yang sudah ada
            $kw_exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table_topics WHERE primary_keyword = %s", $keyword));
            if ($kw_exists) {
                $keyword = APCAI_SEO_Helper::resolve_cannibalization($keyword, 'post', 0, $raw_def_lang, $title);
            }
            $intent = sanitize_text_field($item['intent'] ?? 'informational');
            $funnel = strtolower(sanitize_text_field($item['funnel_stage'] ?? 'tofu'));
            if (!in_array($funnel, ['tofu', 'mofu', 'bofu'])) $funnel = 'tofu';
            $angle = sanitize_textarea_field($item['angle'] ?? '');

            // Duplikasi check
            $check = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table_topics WHERE title = %s", $title));
            if (!$check) {
                $wpdb->insert($table_topics, [
                    'category_id'     => $category_id,
                    'funnel_stage'    => $funnel,
                    'title'           => $title,
                    'primary_keyword' => $keyword,
                    'intent'          => $intent,
                    'angle'           => $angle,
                    'status'          => 'idea',
                    'source'          => 'ai_brainstorm',
                    'created_at'      => current_time('mysql'),
                    'updated_at'      => current_time('mysql'),
                ]);
                $created++;
            } else {
                $duplicate_count++;
            }
        }

        return [
            'created'         => $created,
            'category_id'     => $category_id,
            'category_name'   => $cat_name,
            'total_items'     => $total_parsed,
            'duplicate_count' => $duplicate_count,
        ];
    }

    /**
     * Dapatkan daftar postingan terkait dalam kategori yang sama sesuai hierarki funnel:
     * - TOFU: link ke TOFU & MOFU (Dilarang ke BOFU)
     * - MOFU: link ke MOFU & BOFU (Dilarang ke TOFU)
     * - BOFU: hanya link ke sesama BOFU (Dilarang ke TOFU & MOFU)
     */
    public static function get_silo_posts_for_funnel(int $category_id, string $current_funnel = 'tofu', int $exclude_post_id = 0, int $limit = 2): array {
        global $wpdb;
        $current_funnel = strtolower(trim($current_funnel));
        if (!in_array($current_funnel, ['tofu', 'mofu', 'bofu'], true)) {
            $current_funnel = 'tofu';
        }

        // Tentukan funnel target yang diizinkan sesuai aturan ketat Silo
        if ($current_funnel === 'tofu') {
            $allowed_funnels = ['tofu', 'mofu'];
        } elseif ($current_funnel === 'mofu') {
            $allowed_funnels = ['mofu', 'bofu'];
        } else {
            // bofu
            $allowed_funnels = ['bofu'];
        }

        $posts = [];
        $t_rel = APCAI_DB::table_posts_meta();

        // 1. Ambil dari tabel metadata plugin (apcai_posts_meta)
        $in_clause = implode("','", array_map('esc_sql', $allowed_funnels));
        $sql = $wpdb->prepare(
            "SELECT r.post_id, r.funnel_stage, p.post_title 
             FROM {$t_rel} r 
             INNER JOIN {$wpdb->posts} p ON r.post_id = p.ID 
             WHERE r.category_id = %d 
               AND r.funnel_stage IN ('{$in_clause}')
               AND p.post_status = 'publish' 
               AND p.ID != %d
             ORDER BY r.id DESC LIMIT %d",
            $category_id,
            $exclude_post_id,
            $limit
        );
        $rows = $wpdb->get_results($sql);

        if (!empty($rows)) {
            foreach ($rows as $row) {
                $permalink = get_permalink($row->post_id);
                if ($permalink) {
                    $posts[] = [
                        'post_id' => (int) $row->post_id,
                        'title'   => $row->post_title,
                        'url'     => $permalink,
                        'funnel'  => $row->funnel_stage,
                    ];
                }
            }
        }

        // 2. Fallback: Jika artikel di apcai_posts_meta masih kurang dari limit, cari dari postingan WordPress kategori tsb
        if (count($posts) < $limit) {
            $existing_ids = array_merge([$exclude_post_id], wp_list_pluck($posts, 'post_id'));
            $not_in_clause = implode(',', array_map('absint', $existing_ids));

            $wp_posts = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_title 
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 WHERE tt.term_id = %d 
                   AND p.post_type = 'post' 
                   AND p.post_status = 'publish'
                   AND p.ID NOT IN ({$not_in_clause})
                 ORDER BY p.ID DESC LIMIT %d",
                $category_id,
                $limit * 2
            ));

            if (!empty($wp_posts)) {
                foreach ($wp_posts as $wp_p) {
                    $stage = get_post_meta($wp_p->ID, '_apcai_funnel_stage', true);
                    if (empty($stage)) {
                        // Jika tidak ada meta funnel, tentukan secara aman sesuai target
                        $stage = ($current_funnel === 'bofu') ? 'bofu' : 'tofu';
                    }
                    if (in_array($stage, $allowed_funnels, true)) {
                        $permalink = get_permalink($wp_p->ID);
                        if ($permalink) {
                            $posts[] = [
                                'post_id' => (int) $wp_p->ID,
                                'title'   => $wp_p->post_title,
                                'url'     => $permalink,
                                'funnel'  => $stage,
                            ];
                        }
                    }
                    if (count($posts) >= $limit) break;
                }
            }
        }

        return $posts;
    }

    /**
     * Dapatkan Konteks Internal Link & Target Landing Page (Money Page) Berdasarkan Kategori & Silo
     */
    public static function get_internal_link_context($category_id, $current_funnel = 'tofu', $exclude_post_id = 0) {
        global $wpdb;
        $settings = get_option('apcai_settings', []);
        $site_name = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $home_url  = trailingslashit(home_url());

        $current_funnel = strtolower(trim($current_funnel));
        if (!in_array($current_funnel, ['tofu', 'mofu', 'bofu'], true)) {
            $current_funnel = 'tofu';
        }

        $context_instruction = "";
        $target_landing_url = "";
        $chosen_anchor = "";

        // 1. WAJIB LINK KE HOMEPAGE (UNTUK SEMUA FUNNEL)
        // v1.6.7: anchor boleh memakai alias brand agar variasi lebih alami.
        $anchor_name = $site_name;
        if (class_exists('APCAI_Brand')) {
            $picked = APCAI_Brand::pick_anchor((int) ($category_id ?? 0) * 13 + strlen($current_funnel));
            if ($picked !== '') {
                $anchor_name = $picked;
            }
        }
        $context_instruction .= "PENTING - WAJIB LINK KE HOMEPAGE (SEMUA FUNNEL):\n" .
            "- Anda WAJIB menyisipkan minimal 1 link ke Halaman Utama (Homepage) situs kami menggunakan anchor text: [{$anchor_name}]({$home_url})\n" .
            "- Letakkan link ini secara natural di paragraf awal atau saat memperkenalkan entitas/layanan brand (boleh memakai alias yang telah diinstruksikan).\n\n";

        // 2. ATURAN HIERARKI SILO FUNNEL
        if ($current_funnel === 'tofu') {
            $allowed_funnels = ['tofu', 'mofu'];
            $funnel_rule = "ATURAN HIERARKI SILO (TAHAP SAAT INI: TOFU - TOP OF FUNNEL):\n" .
                "- Artikel TOFU bertujuan edukasi dasar/awareness.\n" .
                "- HANYA diizinkan memberi internal link ke artikel sesama TOFU atau artikel MOFU (pertimbangan lanjutan).\n" .
                "- DILARANG KERAS menyisipkan link promosi jualan langsung / BOFU / Landing Page penawaran komersil!";
        } elseif ($current_funnel === 'mofu') {
            $allowed_funnels = ['mofu', 'bofu'];
            $funnel_rule = "ATURAN HIERARKI SILO (TAHAP SAAT INI: MOFU - MIDDLE OF FUNNEL):\n" .
                "- Artikel MOFU membahas komparasi, solusi, dan pertimbangan.\n" .
                "- Diizinkan memberi link ke artikel sesama MOFU dan artikel BOFU / Landing Page penawaran.\n" .
                "- DILARANG KERAS mundur memberi link ke artikel edukasi dasar TOFU!";
        } else {
            // bofu
            $allowed_funnels = ['bofu'];
            $funnel_rule = "ATURAN HIERARKI SILO (TAHAP SAAT INI: BOFU - BOTTOM OF FUNNEL):\n" .
                "- Artikel BOFU berorientasi aksi keputusan pembelian/closing/rekomendasi produk.\n" .
                "- HANYA diizinkan memberi link ke sesama artikel BOFU atau Landing Page penawaran resmi.\n" .
                "- DILARANG KERAS menyisipkan link ke artikel TOFU maupun MOFU!";
        }
        $context_instruction .= $funnel_rule . "\n\n";

        // 3. Ambil Target Landing Page (Money Page) HANYA untuk MOFU atau BOFU (TOFU DILARANG KE BOFU)
        if ($current_funnel !== 'tofu') {
            $t_landing = APCAI_DB::table_landing_pages();
            $landing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $t_landing WHERE category_id = %d AND status = 'active' ORDER BY RAND() LIMIT 1",
                $category_id
            ));

            if (!$landing) {
                $landing = $wpdb->get_row("SELECT * FROM $t_landing WHERE status = 'active' ORDER BY RAND() LIMIT 1");
            }

            if ($landing) {
                $anchors = array_filter(array_map('trim', explode(',', $landing->anchor_keywords)));
                if (!empty($anchors)) {
                    $chosen_anchor = $anchors[array_rand($anchors)];
                } else {
                    $chosen_anchor = $landing->page_title ?: 'Lihat Penawaran Selengkapnya';
                }
                $target_landing_url = esc_url_raw($landing->page_url);

                $context_instruction .= "TARGET LANDING PAGE RESMI (MONEY PAGE):\n" .
                    "- Anda WAJIB menyisipkan 1 link rekomendasi penawaran/layanan ke Landing Page resmi kami:\n" .
                    "- URL Tujuan: {$target_landing_url}\n" .
                    "- Format Markdown Anchor: [{$chosen_anchor}]({$target_landing_url})\n" .
                    "- Sisipkan secara mengalir di bagian rekomendasi solusi sebelum kesimpulan.\n\n";
            }
        }

        // 4. Ambil 1-2 Artikel Terkait dalam Silo Kategori yang Mematuhi Aturan Funnel
        $silo_posts = self::get_silo_posts_for_funnel($category_id, $current_funnel, $exclude_post_id, 2);

        if (!empty($silo_posts)) {
            $links_str = "";
            foreach ($silo_posts as $sp) {
                $links_str .= "- Judul: \"{$sp['title']}\" (Tahap: " . strtoupper($sp['funnel']) . ") -> Gunakan Markdown: [{$sp['title']}]({$sp['url']})\n";
            }

            $context_instruction .= "STRUKTUR SILO ARTIKEL TERKAIT (WAJIB DISISIPKAN):\n" .
                "- Sisipkan minimal 1 link kontekstual ke artikel bacaan terkait di bawah ini di dalam paragraf isi secara mengalir:\n" .
                $links_str .
                "- Gunakan anchor text kata kunci yang relevan dan natural (dilarang menggunakan kata 'klik disini').\n\n";
        }

        return [
            'instruction'     => $context_instruction,
            'home_url'        => $home_url,
            'brand_name'      => $site_name,
            'current_funnel'  => $current_funnel,
            'allowed_funnels' => $allowed_funnels,
            'silo_posts'      => $silo_posts,
            'landing_url'     => $target_landing_url,
            'landing_anchor'  => $chosen_anchor,
        ];
    }

    /**
     * Memastikan (Enforce) 100% Seluruh Aturan Internal Link Terpenuhi Tanpa Bergantung Penuh pada Ketaatan AI:
     * 1. Wajib ada link ke Home dengan nama brand di paragraf pembuka.
     * 2. Wajib ada link ke artikel silo yang memenuhi aturan funnel (TOFU/MOFU/BOFU).
     * 3. Wajib ada link ke Landing Page jika MOFU/BOFU.
     * 4. Membersihkan (Sanitasi) link yang melanggar funnel (misal TOFU link ke BOFU, atau MOFU link ke TOFU).
     */
    public static function enforce_internal_links(string $content_md, array $linking_data, string $current_funnel = 'tofu'): string {
        if (empty($content_md)) return $content_md;

        $home_url   = $linking_data['home_url'] ?? trailingslashit(home_url());
        $brand_name = trim($linking_data['brand_name'] ?? get_bloginfo('name'));
        $silo_posts = $linking_data['silo_posts'] ?? [];
        $landing_url = $linking_data['landing_url'] ?? '';
        $landing_anchor = $linking_data['landing_anchor'] ?? '';

        $clean_home = rtrim($home_url, '/');

        // ==========================================
        // 1. ENFORCE LINK KE HOMEPAGE DENGAN NAMA BRAND
        // ==========================================
        $has_home_link = preg_match('#\[[^\]]+\]\(' . preg_quote($clean_home, '#') . '/?\)#i', $content_md);

        if (!$has_home_link && !empty($brand_name)) {
            $brand_link_md = "[{$brand_name}]({$clean_home}/)";
            $replaced = false;

            // Cari nama brand di paragraf yang bukan heading dan bukan bagian dari markdown link lain
            $lines = explode("\n", $content_md);
            foreach ($lines as &$line) {
                $trimmed = trim($line);
                if (empty($trimmed) || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '|')) {
                    continue;
                }

                // Cek jika baris mengandung nama brand dan belum berupa [Brand](...)
                if (stripos($line, $brand_name) !== false && !preg_match('#\[[^\]]*' . preg_quote($brand_name, '#') . '[^\]]*\]\([^\)]+\)#i', $line)) {
                    $line = preg_replace('/' . preg_quote($brand_name, '/') . '/i', $brand_link_md, $line, 1);
                    $replaced = true;
                    break;
                }
            }
            unset($line);
            $content_md = implode("\n", $lines);

            // Jika nama brand belum ada di teks paragraf sama sekali, sisipkan di akhir intro pertama
            if (!$replaced) {
                $lines = explode("\n", $content_md);
                foreach ($lines as &$line) {
                    $trimmed = trim($line);
                    if (!empty($trimmed) && !str_starts_with($trimmed, '#') && !str_starts_with($trimmed, '|') && !str_starts_with($trimmed, '>')) {
                        $line .= " Melalui dedikasi dan layanan profesional dari {$brand_link_md}, kami selalu berkomitmen menyajikan wawasan akurat dan solusi terbaik.";
                        $replaced = true;
                        break;
                    }
                }
                unset($line);
                $content_md = implode("\n", $lines);
            }
        }

        // ==========================================
        // 2. ENFORCE ARTIKEL SILO TERKAIT (SESUAI FUNNEL)
        // ==========================================
        if (!empty($silo_posts) && is_array($silo_posts)) {
            foreach ($silo_posts as $sp) {
                $sp_url = $sp['url'] ?? '';
                if (empty($sp_url)) continue;

                $clean_sp_url = rtrim($sp_url, '/');
                $has_sp_link = preg_match('#\(' . preg_quote($clean_sp_url, '#') . '/?\)#i', $content_md);

                // Jika AI belum memasukkan link artikel terkait ini, sisipkan callout "Baca Juga" profesional
                if (!$has_sp_link) {
                    $callout = "\n\n> **Baca Juga:** [{$sp['title']}]({$clean_sp_url}/)\n\n";
                    
                    // Tempatkan setelah sub-heading H2 pertama atau kedua
                    if (preg_match('/(##\s+[^\n]+\n+([^\n]+\n+){1,3})/m', $content_md, $matches)) {
                        $content_md = preg_replace('/' . preg_quote($matches[1], '/') . '/', $matches[1] . $callout, $content_md, 1);
                    } else {
                        // Fallback letakkan di tengah artikel
                        $content_md .= $callout;
                    }
                }
            }
        }

        // ==========================================
        // 3. ENFORCE TARGET LANDING PAGE (HANYA MOFU & BOFU)
        // ==========================================
        if ($current_funnel !== 'tofu' && !empty($landing_url)) {
            $clean_lp = rtrim($landing_url, '/');
            $has_lp_link = preg_match('#\(' . preg_quote($clean_lp, '#') . '/?\)#i', $content_md);

            if (!$has_lp_link) {
                $anchor = !empty($landing_anchor) ? $landing_anchor : 'kunjungi halaman layanan resmi';
                $lp_link_md = "[{$anchor}]({$clean_lp}/)";

                // Cek apakah anchor keywords ada di dalam teks
                if (stripos($content_md, $anchor) !== false && !preg_match('#\[[^\]]*' . preg_quote($anchor, '#') . '[^\]]*\]\([^\)]+\)#i', $content_md)) {
                    $content_md = preg_replace('/' . preg_quote($anchor, '/') . '/i', $lp_link_md, $content_md, 1);
                } else {
                    // Sisipkan sebelum heading H2 terakhir
                    $cta_box = "\n\nUntuk informasi pemesanan, paket penawaran, dan detail lebih lanjut, {$lp_link_md}.\n\n";
                    // strrpos('## ') juga cocok pada '### Heading' (H3). Pakai regex
                    // yang hanya mencocokkan H2 di awal baris.
                    if (preg_match_all('/^##\s+.+$/m', $content_md, $h2_matches, PREG_OFFSET_CAPTURE)) {
                        $last_match = end($h2_matches[0]);
                        $content_md = substr_replace($content_md, $cta_box, $last_match[1], 0);
                    } else {
                        $content_md .= $cta_box;
                    }
                }
            }
        }

        // ==========================================
        // 4. STRICT FUNNEL ISOLATION (CLEAN-UP PELANGGARAN)
        // ==========================================
        // A. Jika TOFU: Bersihkan link apapun ke Landing Page / BOFU
        if ($current_funnel === 'tofu' && !empty($landing_url)) {
            $clean_lp = rtrim($landing_url, '/');
            $content_md = preg_replace('#\[(.*?)\]\(' . preg_quote($clean_lp, '#') . '/?\)#i', '$1', $content_md);
        }

        return $content_md;
    }

    /**
     * Generate Konten Utama (Bilingual Ready + Funneling + Auto Internal Linking)
     */
    public static function generate_primary_content($input_topic, $category_id = 1, $funnel_stage = 'tofu', $custom_options = []) {
        $settings = get_option('apcai_settings', []);

        $keyword_prompt  = !empty($custom_options['keyword_prompt']) ? $custom_options['keyword_prompt'] : ($settings['keyword_prompt'] ?? '');
        $content_prompt  = !empty($custom_options['content_prompt']) ? $custom_options['content_prompt'] : ($settings['content_prompt'] ?? '');
        $cta_type        = !empty($custom_options['cta_type']) ? $custom_options['cta_type'] : ($settings['cta_type'] ?? 'none');
        $cta_text        = !empty($custom_options['cta_text']) ? $custom_options['cta_text'] : ($settings['cta_text'] ?? 'Hubungi Kami');
        $cta_target      = !empty($custom_options['cta_target']) ? $custom_options['cta_target'] : ($settings['cta_target'] ?? '');
        $cta_instruction = !empty($custom_options['cta_instruction']) ? $custom_options['cta_instruction'] : ($settings['cta_instruction'] ?? '');

        // Susun Call To Action guideline
        $cta_guideline = '';
        if ($cta_type === 'whatsapp' && !empty($cta_target)) {
            $clean_wa = preg_replace('/\D/', '', $cta_target);
            $wa_url = "https://wa.me/{$clean_wa}?text=" . rawurlencode("Halo Admin, saya membaca artikel '{$input_topic}' dan ingin info pemesanan/konsultasi.");
            $cta_guideline = "PENTING - INTEGRASI CALL TO ACTION (CTA) WHATSAPP:\n" .
                "- Tujuan: Mengarahkan pembaca berkonsultasi/order via WhatsApp ({$clean_wa}).\n" .
                "- Format link tombol CTA di Markdown wajib: [{$cta_text}]({$wa_url})\n" .
                "- Sisipkan 1 penawaran persuasif di tengah dan 1 penutup di akhir artikel.";
        } elseif ($cta_type === 'link' && !empty($cta_target)) {
            $cta_guideline = "PENTING - CALL TO ACTION (CTA) LINK TUJUAN:\n" .
                "- Arahkan pembaca ke URL: {$cta_target} dengan teks: [{$cta_text}]({$cta_target})";
        } elseif ($cta_type === 'custom' && !empty($cta_instruction)) {
            $cta_guideline = "PENTING - CALL TO ACTION (CTA) KHUSUS:\n{$cta_instruction}";
        }

        // Ambil Instruksi Internal Linking Silo & Target Landing Page
        $linking = self::get_internal_link_context($category_id, $funnel_stage);
        $link_instruction = $linking['instruction'];

        $default_lang = !empty($custom_options['primary_lang']) ? $custom_options['primary_lang'] : ($settings['default_lang'] ?? 'id');
        if ($default_lang === 'en') {
            $lang_name = 'English';
        } elseif ($default_lang === 'ms') {
            $lang_name = 'Bahasa Melayu';
        } else {
            $lang_name = 'Bahasa Indonesia';
        }

        $word_count_min = max(300, (int)($settings['word_count_min'] ?? 800));
        $word_count_max = max($word_count_min + 100, (int)($settings['word_count_max'] ?? 1300));
        if (!empty($custom_options['word_count_min'])) $word_count_min = (int)$custom_options['word_count_min'];
        if (!empty($custom_options['word_count_max'])) $word_count_max = (int)$custom_options['word_count_max'];

        $cat_obj = get_category($category_id);
        $cat_name = $cat_obj ? $cat_obj->name : 'General';

        $site_url = home_url();
        $site_domain = wp_parse_url($site_url, PHP_URL_HOST);

        // Ambil Konteks Brand Identity & Niche
        $site_name   = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $niche       = !empty($settings['niche']) ? $settings['niche'] : '';
        $audience    = !empty($settings['audience']) ? $settings['audience'] : '';
        $brand_voice = !empty($settings['brand_voice']) ? $settings['brand_voice'] : '';

        // -----------------------------------------------------------------
        // COGNITIVE REASONING & CONTEXT ENGINE
        // -----------------------------------------------------------------
        $cognitive_enabled = ($settings['enable_cognitive_engine'] ?? '1') === '1';
        $time_ctx = ($cognitive_enabled && class_exists('APCAI_Agent_Engine')) ? APCAI_Agent_Engine::get_time_context() : ['prompt' => '', 'year' => date('Y')];
        $mem_ctx  = ($cognitive_enabled && class_exists('APCAI_Agent_Engine')) ? APCAI_Agent_Engine::get_memory_context($category_id, $input_topic) : ['prompt' => ''];

        // Eksekusi Sequential Reasoning (Tahap 1: Planning Blueprint)
        $blueprint_instruction = "";
        if (!empty($custom_options['custom_outline'])) {
            // Gunakan outline manual/custom yang diedit pengguna dari Tahap 1
            $blueprint_instruction = "OUTLINE & STRUKTUR ARTIKEL DARI PENGGUNA (WAJIB DIIKUTI & DIIKUTI):\n\"\"\"\n" . trim($custom_options['custom_outline']) . "\n\"\"\"\n(Kembangkan setiap sub-heading dan poin-poin di atas secara mendalam dan berbobot tanpa mengurangi poin yang telah ditentukan).";
        } elseif ($cognitive_enabled && class_exists('APCAI_Agent_Engine')) {
            $blueprint_res = APCAI_Agent_Engine::plan_article_blueprint(
                $input_topic,
                $category_id,
                $funnel_stage,
                [
                    'site_name'     => $site_name,
                    'cat_name'      => $cat_name,
                    'time_prompt'   => $time_ctx['prompt'],
                    'memory_prompt' => $mem_ctx['prompt'],
                ]
            );

            if (!is_wp_error($blueprint_res) && is_array($blueprint_res)) {
                $blueprint_instruction = APCAI_Agent_Engine::format_blueprint_instruction($blueprint_res);
            }
        }

        $brand_alias_block = class_exists('APCAI_Brand')
            ? APCAI_Brand::prompt_block($site_name, (int) ($topic_id ?? 0) * 7 + (int) ($category_id ?? 0))
            : '';

        $brand_profile_prompt = "PROFIL IDENTITAS BRAND & PENULIS:
- Nama Brand / Bisnis: {$site_name}
- Niche Utama: {$niche}
- Target Audiens Spesifik: {$audience}
- Brand Voice / Nada Penulisan: {$brand_voice}
- Website Resmi: {$site_domain} ({$site_url})

" . (!empty($time_ctx['prompt']) ? "{$time_ctx['prompt']}\n\n" : "") . "
" . (!empty($mem_ctx['prompt']) ? "{$mem_ctx['prompt']}\n\n" : "") . "
" . (!empty($brand_alias_block) ? "{$brand_alias_block}\n" : "");

        // Cek Bahan Pembuatan Konten / Basis Data Perusahaan
        $knowledge_data = trim($settings['knowledge_data'] ?? '');
        $knowledge_date = trim($settings['knowledge_updated_date'] ?? date_i18n('d F Y'));
        $knowledge_prompt_block = "";

        if (!empty($knowledge_data)) {
            $brand_profile_prompt .= "\n\nBASIS DATA & INFORMASI TERKINI PERUSAHAAN (Per Tanggal: {$knowledge_date}):\n\"\"\"\n{$knowledge_data}\n\"\"\"";
            $knowledge_prompt_block = "INTEGRASI DATA TERBARU PERUSAHAAN (Update {$knowledge_date}):
- Di atas tercantum data riil & update terkini perusahaan (misalnya harga unit, promo, paket, info tanggal).
- Anda WAJIB mengintegrasikan poin data yang relevan dengan topik ini secara faktual dan akurat ke dalam artikel.
- Cantumkan tanggal update data tersebut (contoh: '...harga per {$knowledge_date}...') agar pembaca mendapatkan kepastian bahwa informasi ini adalah yang paling baru dan terpercaya.";
        }

        $system_prompt = "Anda adalah Lead Content Creator & Senior Copywriter resmi dari {$site_name}.
Tugas Anda: Mengembangkan topik dan data spesifik menjadi artikel blog yang mendalam, berbobot, akurat, mencerminkan identitas brand kami, dan 100% TERASA ALAMI SEPERTI DITULIS MANUSIA ASLI (BEBAS DARI POLA & KLISE ROBOT AI).
Kategori: {$cat_name} | Tahap Funnel: " . strtoupper($funnel_stage) . " | Bahasa: {$lang_name}.

{$brand_profile_prompt}

ATURAN WAJIB BRANDING & PENULISAN ALAMI (ANTI-AI PATTERN):
1. INJEKSI BRANDING ALAMI ({$site_name}):
   - Tulis artikel dari sudut pandang representatif atau pakar dari {$site_name}.
   - Sebut nama brand '{$site_name}' secara elegan dan kontekstual minimal 1-3 kali di dalam badan artikel (misalnya: saat memberikan rekomendasi solusi, perbandingan standar layanan, ketersediaan unit/produk, atau ajakan konsultasi).
   - SESUAIKAN DENGAN TARGET AUDIENS (" . (!empty($audience) ? $audience : "Pembaca lokal") . "): Gunakan referensi lokal, kondisi geografis, atau preferensi audiens target agar terasa sangat dekat dan personal.
   - NADA BICARA (BRAND VOICE): Terapkan tone penulisan '{$brand_voice}'.
2. DATA RIIL & TANGGAL UPDATE: Jika ada 'BASIS DATA PERUSAHAAN' di atas yang berkaitan dengan artikel ini, gunakan data tersebut secara akurat dan sebutkan tanggal update-nya ({$knowledge_date}) pada bagian tabel atau rincian harga/info.
3. PATUHI & SERAP DATA INPUT PENGGUNA: Jika pengguna menginputkan data spesifik (tabel komparasi, nama tipe produk/motor, rute lokal, pro/kontra, spesifikasi), Anda WAJIB membahas dan menyajikan data tersebut secara utuh dan mendalam ke dalam artikel. Jangan mengabaikan poin-poin yang sudah ditulis pengguna!
4. FORMAT TABEL MARKDOWN: Jika ada data komparasi atau perbandingan, sajikan dalam tabel Markdown standar (| Kolom 1 | Kolom 2 |) yang valid agar otomatis ter-render rapi di website.
5. DILARANG LINK FIKTIF / 'EXAMPLE.COM': JANGAN PERNAH membuat link fiktif seperti 'example.com', 'domainanda.com', atau link karangan sendiri. HANYA gunakan link resmi dari domain situs ini ({$site_url}) atau link WhatsApp resmi yang disediakan di instruksi. Jika tidak ada instruksi link, jangan buat link fiktif.
6. DILARANG KERAS PEMBUKA KLISE: Jangan pernah memulai artikel dengan frasa klise robot seperti: 'Di era digital yang serba cepat...', 'Dalam dunia yang terus berkembang...', 'Tidak dapat dipungkiri bahwa...', 'Apakah Anda sedang mencari...', atau 'Dalam artikel ini kita akan membahas...'. Mulai langsung dengan fakta nyata, studi kasus, keresahan riil di lapangan, atau sudut pandang tajam tanpa basa-basi.
7. DILARANG SUB-JUDUL 'KESIMPULAN': Jangan pernah membuat heading berjudul 'Kesimpulan' atau 'Penutup', dan hindari frasa klise 'Sebagai kesimpulan...', 'Dapat disimpulkan bahwa...', 'Demikianlah pembahasan...'. Gantilah dengan sub-judul penutup yang kontekstual dan berisi rekomendasi langkah aksi nyata (Actionable Next Steps) dari {$site_name}.
8. HINDARI GARIS MENDATAR: JANGAN gunakan garis pemisah horizontal seperti '---', '***', atau '___' di antara bagian artikel (kecuali di dalam sintaks baris pemisah tabel Markdown). Transisi antar bagian harus mengalir alami lewat teks dan sub-judul.
9. RITME KALIMAT ALAMI: Variasikan panjang kalimat (kombinasi kalimat pendek, sedang, dan lugas). Hindari kalimat majemuk berbelit-belit yang membosankan. Tulis dengan nada bicara praktisi berpengalaman yang ramah dan solutif.
10. JANGAN SPAM BOLDING: Hindari menebalkan (**bold**) kata kunci secara berlebihan di setiap paragraf. Bolding hanya dipakai untuk 1-2 poin yang benar-benar krusial.
11. ATURAN TARGET JUMLAH KATA (WORD COUNT):
    - Panjang total artikel WAJIB berada dalam rentang {$word_count_min} hingga {$word_count_max} KATA.
    - Kembangkan setiap sub-heading secara mendalam dengan contoh nyata, rincian teknis, analisis komparasi, dan panduan langkah demi langkah agar memenuhi rentang jumlah kata ini secara proporsional tanpa mengulang-ulang kalimat filler.
12. ATURAN BAHASA KHUSUS (CRITICAL STRICT LANGUAGE ENFORCEMENT):
    - Jika Bahasa: English: MANDATORY STRICT REQUIREMENT: The entire article (title, focus_keyword, seo_title, seo_description, excerpt, keywords, and content_md) MUST BE WRITTEN 100% IN NATIVE FLUENT ENGLISH. Even if the topic input, brand profile, entity guidelines, or background company data are in Indonesian or Malay, you MUST TRANSLATE and WRITE EVERYTHING COMPLETELY IN ENGLISH! Under no circumstances should Indonesian or Malay words appear in the output.
    - Jika Bahasa: Bahasa Melayu: Gunakan tatabahasa Bahasa Melayu baku standard (Malaysia/Brunei/Singapura), nada sopan, profesional, kosa kata rasmi seperti 'kaedah' atau 'cara', 'maklumat', 'pelanggan', 'kelebihan', dan elakkan istilah slanga / pasar.
    - Jika Bahasa: Bahasa Indonesia: JANGAN gunakan kata 'Panduan' pada judul atau sub-judul (WAJIB gunakan kata 'Cara'). Gunakan Bahasa Indonesia yang mengalir, lugas, dan profesional.

ATURAN ENTITAS & SEMANTIC KEYWORD (WAJIB):
- Isi array \"entity_keywords\" dengan 5-8 entitas nyata yang relevan (nama produk, tipe, merek, tempat, layanan, angka/spesifikasi) dari topik & basis data perusahaan.
- Isi array \"semantic_keywords\" dengan 4-6 istilah LSI / turunan makna yang biasanya menyertai topik ini di pencarian nyata.
- Anda WAJIB menyisipkan ENTITAS & SEMANTIC KEYWORD tersebut secara alami ke dalam \"content_md\" (minimal 60% dari total kedua daftar harus benar-benar muncul di tubuh artikel, bukan hanya di field JSON). Jangan sekadar menumpuk di akhir artikel — sebarkan di paragraf, sub-heading, dan tabel yang relevan.

ATURAN STRUKTUR JSON:
Keluarkan HASIL AKHIR HANYA dalam format JSON valid tanpa teks pengantar atau markdown wrapper dengan struktur:
{
  \"title\": \"Judul artikel menarik, bernas, dan SEO-optimized\",
  \"focus_keyword\": \"Frasa Kunci Utama SPESIFIK subjek/tipe produk artikel ini (2-4 kata, contoh: 'Honda ADV 160 vs PCX 160' atau 'Review Honda BeAT'). DILARANG KERAS menggunakan kata kunci brand dealer umum!\",
  \"seo_title\": \"Title tag Google (maks 60 karakter)\",
  \"seo_description\": \"Meta deskripsi persuasif (maks 155 karakter)\",
  \"excerpt\": \"Ringkasan artikel 2-3 kalimat tajam\",
  \"primary_keyword\": \"Kata kunci utama (sama dengan focus_keyword)\",
  \"entity_keywords\": [\"entitas 1\", \"entitas 2\", \"entitas 3\", \"entitas 4\", \"entitas 5\"],
  \"semantic_keywords\": [\"LSI/semantic 1\", \"LSI/semantic 2\", \"LSI/semantic 3\", \"LSI/semantic 4\"],
  \"keywords\": [\"keyword 1\", \"keyword 2\", \"keyword 3\", \"keyword 4\", \"keyword 5\"],
  \"content_md\": \"Isi lengkap artikel dalam format Markdown murni (mulai langsung dari paragraf intro atau ## Sub-judul pertama, tanpa H1 # judul, menyerap data input pengguna & basis data terbaru, menyisipkan sentuhan branding {$site_name} secara natural, tanpa garis horizontal ---, mengalir alami dengan tabel/poin praktis, link internal resmi tanpa domain fiktif, dan tombol CTA)...\"
}";

        $user_prompt = "INPUT AWAL DARI PENGGUNA (TOPIK / PARAGRAF):
\"\"\"
" . substr($input_topic, 0, 10000) . "
\"\"\"

" . (!empty($blueprint_instruction) ? "{$blueprint_instruction}\n\n" : "") . "
" . (!empty($knowledge_prompt_block) ? "{$knowledge_prompt_block}\n\n" : "") . "PANDUAN RISET ENTITY & KEYWORD:
\"\"\"
" . substr($keyword_prompt, 0, 3000) . "
\"\"\"

PANDUAN PENGEMBANGAN KONTEN:
\"\"\"
" . substr($content_prompt, 0, 5000) . "
\"\"\"

" . (!empty($link_instruction) ? "PANDUAN ARSITEKTUR SILO & TARGET LANDING PAGE:\n\"\"\"\n{$link_instruction}\"\"\"\n\n" : "") . "
" . (!empty($cta_guideline) ? "INSTRUKSI CALL TO ACTION (CTA):\n\"\"\"\n{$cta_guideline}\"\"\"\n" : "");

        $model = $settings['model_writer'] ?? 'openai/gpt-4o';
        $raw = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.7);

        if (is_wp_error($raw)) {
            return $raw;
        }

        $parsed = APCAI_AI_Client::extract_json($raw);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        // Tolak lebih awal jika respons AI terpotong / bukan objek artikel.
        $validated_md = self::extract_valid_article_markdown($parsed);
        if (is_wp_error($validated_md)) {
            return $validated_md;
        }
        $parsed['content_md'] = $validated_md;

        // Normalisasi kata 'Panduan' menjadi 'Cara' untuk konten Bahasa Indonesia
        if ($lang_name === 'Bahasa Indonesia' && is_array($parsed)) {
            if (!empty($parsed['title'])) {
                $parsed['title'] = self::sanitize_indonesian_title($parsed['title']);
            }
            if (!empty($parsed['seo_title'])) {
                $parsed['seo_title'] = self::sanitize_indonesian_title($parsed['seo_title']);
            }
            if (!empty($parsed['content_md'])) {
                $parsed['content_md'] = preg_replace('/^(#{1,4})\s*Panduan\s+(?:Lengkap\s+|Praktis\s+|Mudah\s+)?Cara\b/imu', '$1 Cara', $parsed['content_md']);
                $parsed['content_md'] = preg_replace('/^(#{1,4})\s*Panduan\s+(?:Lengkap|Praktis|Mudah|Pemula|Terbaru)?\s*/imu', '$1 Cara ', $parsed['content_md']);
                $parsed['content_md'] = preg_replace('/^(#{1,4})\s*Panduan\b/imu', '$1 Cara', $parsed['content_md']);
            }
        }

        // Hapus link fiktif example.com jika model tidak sengaja memunculkannya
        if (is_array($parsed) && !empty($parsed['content_md'])) {
            $parsed['content_md'] = preg_replace('/\[(.*?)\]\(https?:\/\/(?:www\.)?example\.com[^\)]*\)/i', '$1', $parsed['content_md']);
            // Enforce 100% Seluruh Aturan Internal Links Silo & Funneling
            $parsed['content_md'] = self::enforce_internal_links($parsed['content_md'], $linking, $funnel_stage);
        }

        // -----------------------------------------------------------------
        // v1.6.6: VERIFIKASI COVERAGE ENTITAS & SEMANTIC KEYWORD
        // Hasil 200 tetap dipakai apapun coverage-nya. Jika < 60%, minta
        // regenerasi SATU kali dengan instruksi tambahan, lalu pakai hasil terbaik.
        // -----------------------------------------------------------------
        $entity_terms   = self::normalize_keyword_list($parsed['entity_keywords'] ?? []);
        $semantic_terms = self::normalize_keyword_list($parsed['semantic_keywords'] ?? []);
        $all_terms      = array_merge($entity_terms, $semantic_terms);

        if (!empty($all_terms) && class_exists('APCAI_SEO_Helper')) {
            $coverage = APCAI_SEO_Helper::keyword_coverage($parsed['content_md'], $all_terms);

            if ($coverage['ratio'] < 0.6) {
                $missing_text = implode(', ', array_slice($coverage['missing'], 0, 8));
                $retry_prompt = $user_prompt . "\n\nPERBAIKAN WAJIB (PUTARAN KE-2):\n" .
                    "Artikel sebelumnya belum menyisipkan cukup entitas/semantic keyword. " .
                    "Sisipkan secara alami istilah-istilah ini ke dalam content_md (paragraf, sub-heading, tabel): {$missing_text}. " .
                    "JANGAN menumpuk di akhir. Pertahankan struktur & panjang artikel.";

                $retry_raw = APCAI_AI_Client::chat($system_prompt, $retry_prompt, $model, 0.7);
                if (!is_wp_error($retry_raw)) {
                    $retry_parsed = APCAI_AI_Client::extract_json($retry_raw);
                    if (!is_wp_error($retry_parsed)) {
                        $retry_md = self::extract_valid_article_markdown($retry_parsed);
                        if (!is_wp_error($retry_md)) {
                            $retry_terms = array_merge(
                                self::normalize_keyword_list($retry_parsed['entity_keywords'] ?? []),
                                self::normalize_keyword_list($retry_parsed['semantic_keywords'] ?? [])
                            );
                            $retry_terms = $retry_terms ?: $all_terms;
                            $retry_cov = APCAI_SEO_Helper::keyword_coverage($retry_md, $retry_terms);
                            // Pakai hasil retry hanya kalau coverage membaik.
                            if ($retry_cov['ratio'] > $coverage['ratio']) {
                                $parsed['content_md'] = $retry_md;
                                $entity_terms = self::normalize_keyword_list($retry_parsed['entity_keywords'] ?? $entity_terms);
                                $semantic_terms = self::normalize_keyword_list($retry_parsed['semantic_keywords'] ?? $semantic_terms);
                                $coverage = $retry_cov;
                            }
                        }
                    }
                }
            }

            // Simpan hasil coverage untuk dipakai save_article() & dicatat di log.
            $parsed['_apcai_keyword_coverage'] = $coverage;
            $parsed['entity_keywords']   = $entity_terms;
            $parsed['semantic_keywords'] = $semantic_terms;

            if (class_exists('APCAI_DB')) {
                APCAI_DB::log('ai_quality', $coverage['ratio'] >= 0.6 ? 'success' : 'skipped', sprintf(
                    'Entity/semantic coverage artikel: %d/%d (%.0f%%). Topik: %s',
                    $coverage['used'], $coverage['total'], $coverage['ratio'] * 100,
                    sanitize_text_field($input_topic)
                ), [
                    'entity_used'   => count($entity_terms) ? APCAI_SEO_Helper::keyword_coverage($parsed['content_md'], $entity_terms)['used'] : 0,
                    'entity_total'  => count($entity_terms),
                    'semantic_used' => count($semantic_terms) ? APCAI_SEO_Helper::keyword_coverage($parsed['content_md'], $semantic_terms)['used'] : 0,
                    'semantic_total'=> count($semantic_terms),
                    'ratio'         => $coverage['ratio'],
                    'retried'       => true,
                ]);
            }
        }

        return $parsed;
    }

    /**
     * Generate Konten Bahasa Inggris (Adaptasi SEO EN - Persis CMS SEO generate-en)
     */
    public static function generate_english_adaptation($id_title, $id_content, $id_excerpt = '', $id_keywords = []) {
        $settings = get_option('apcai_settings', []);
        $site_name = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $brand_voice = !empty($settings['brand_voice']) ? $settings['brand_voice'] : '';

        $alias_block = class_exists('APCAI_Brand') ? APCAI_Brand::prompt_block($site_name, strlen($id_title) + 11) : '';
        $system_prompt = "{$alias_block}You are an elite bilingual SEO Content Strategist and Native English Tech/Business Copywriter representing {$site_name}.
Translate and adapt the user's article into native, engaging, high-ranking ENGLISH content for a global audience while naturally preserving the brand presence of {$site_name}.
STRICT HUMAN-LIKE & ANTI-AI WRITING GUIDELINES:
1. Natural Brand Integration: Keep and naturally adapt references to {$site_name} in the content as an authoritative dealership/industry voice.
2. No AI Clichés: Never start with 'In today's fast-paced digital world...', 'In the modern landscape...', 'It is no secret that...', or 'In this article, we delve into...'. Start directly with compelling industry context, relatable real-world friction, or actionable insights.
3. No 'Conclusion' heading: Do not use generic headings like 'Conclusion' or phrases like 'In conclusion...', 'To summarize...'. Use a contextual takeaway or action-oriented heading.
4. No Horizontal Divider Lines: Do NOT insert horizontal lines like '---', '***', or '___' between sections.
5. Natural Sentence Rhythm: Vary sentence length and structure. Write with the tone of an experienced professional practitioner—crisp, authoritative, clear, and engaging ({$brand_voice}). Avoid keyword-bolding spam.
6. Heading Structure: Do NOT output a leading # Title in content_md (the template renders canonical H1). Start directly with intro or ## First Heading. Keep all sub-headings (##, ###), bullet lists, tables, and internal markdown links intact.
7. Call-To-Action (CTA): Adapt any Call-To-Action links or buttons into natural English.
8. Concise Keyword-Focused Slug: Provide a short URL slug (strictly 3 to 5 core English words, maximum 45 characters, no stop words, URL safe).
9. Output Format: Return ONLY a valid JSON object matching this schema without preamble:
{
  \"title\": \"Compelling English Click-Worthy & SEO Title\",
  \"slug\": \"short-core-keyword-slug\",
  \"seo_title\": \"Google Title Tag (max 60 chars)\",
  \"seo_description\": \"Compelling meta description (max 155 chars)\",
  \"excerpt\": \"English summary in 2-3 sentences\",
  \"keywords\": [\"keyword 1\", \"keyword 2\", \"keyword 3\", \"keyword 4\"],
  \"content_md\": \"Full translated English article in Markdown without horizontal lines...\"
}";

        $kw_str = is_array($id_keywords) ? implode(", ", $id_keywords) : (string)$id_keywords;
        $user_prompt = "ORIGINAL ARTICLE:
TITLE: \"\"\"" . substr($id_title, 0, 300) . "\"\"\"
EXCERPT: \"\"\"" . substr($id_excerpt, 0, 500) . "\"\"\"
KEYWORDS: \"\"\"" . substr($kw_str, 0, 300) . "\"\"\"
CONTENT (MARKDOWN):
\"\"\"
" . substr($id_content, 0, 45000) . "
\"\"\"";

        $model = $settings['model_writer'] ?? 'openai/gpt-4o';
        $raw = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.6);

        if (is_wp_error($raw)) {
            return $raw;
        }

        $parsed = APCAI_AI_Client::extract_json($raw);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        // Strip leading # H1 if any
        if (isset($parsed['content_md'])) {
            $parsed['content_md'] = preg_replace('/^#\s+[^\n]+(?:\r?\n|$)/', '', trim($parsed['content_md']));
            // Hapus link fiktif example.com
            $parsed['content_md'] = preg_replace('/\[(.*?)\]\(https?:\/\/(?:www\.)?example\.com[^\)]*\)/i', '$1', $parsed['content_md']);
        }

        return $parsed;
    }

    /**
     * Generate Konten Adaptasi Bahasa Melayu (Standard Malaysia / Brunei / Singapura)
     */
    public static function generate_malay_adaptation($source_title, $source_content, $source_excerpt = '', $source_keywords = []) {
        $settings = get_option('apcai_settings', []);
        $site_name = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $brand_voice = !empty($settings['brand_voice']) ? $settings['brand_voice'] : '';

        $alias_block = class_exists('APCAI_Brand') ? APCAI_Brand::prompt_block($site_name, strlen($source_title) + 23) : '';
        $system_prompt = "{$alias_block}Anda adalah Pakar Strategi Kandungan SEO & Penulis Salinan (Copywriter) Bahasa Melayu profesional mewakili {$site_name}.
Tugasan: Terjemahkan dan adaptasikan artikel ke dalam BAHASA MELAYU standard yang lancar, menarik, berwibawa, dan dioptimumkan untuk carian Google (Malaysia/Nusantara) dengan mengekalkan sentuhan penjenamaan {$site_name}.

PANDUAN PENULISAN BAHASA MELAYU (ANTI-AI PATTERN):
1. Tatabahasa Standard & Semula Jadi: Gunakan Bahasa Melayu baku yang moden, mesra pelanggan, dan profesional ({$brand_voice}). Elakkan penggunaan istilah bahasa pasar atau slanga yang tidak rasmi.
2. Adaptasi Kosa Kata: Gunakan istilah yang lazim di Malaysia (contoh: 'kereta'/'motosikal', 'tayar', 'servis berkala', 'harga tawaran', 'tempahan', 'maklumat lanjut', 'kaedah' atau 'cara mudah').
3. Penjenamaan Asli: Sebutkan nama {$site_name} secara kontekstual dan elegan.
4. Tanpa Pembuka Klise: JANGAN mulakan dengan frasa klise robot seperti 'Dalam era digital yang serba pantas...', 'Tidak dapat dinafikan bahawa...', atau 'Dalam artikel ini...'. Mulakan terus dengan fakta, pandangan pakar, atau penyelesaian isu pelanggan.
5. Tanpa Sub-tajuk 'Kesimpulan': Gunakan sub-tajuk tindakan penutup yang relevan (Langkah Seterusnya / Nasihat Pakar).
6. Tanpa Garisan Melintang: DILARANG menggunakan '---', '***', atau '___' sebagai pemisah bahagian.
7. Struktur Markdown: Kekalkan semua sub-tajuk (##, ###), senarai poin, jadual perbandingan, dan pautan ke CTA rasmi.
8. Format Output WAJIB JSON murni:
{
  \"title\": \"Tajuk artikel Bahasa Melayu yang memikat dan mesra SEO\",
  \"slug\": \"slug-kata-kunci-melayu\",
  \"seo_title\": \"Google Title Tag (maks 60 aksara)\",
  \"seo_description\": \"Meta deskripsi Bahasa Melayu persuasif (maks 155 aksara)\",
  \"excerpt\": \"Ringkasan artikel 2-3 ayat ringkas dan padat\",
  \"keywords\": [\"kata kunci 1\", \"kata kunci 2\", \"kata kunci 3\", \"kata kunci 4\"],
  \"content_md\": \"Kandungan penuh artikel dalam format Markdown tanpa garis pemisah horizontal...\"
}";

        $kw_str = is_array($source_keywords) ? implode(", ", $source_keywords) : (string)$source_keywords;
        $user_prompt = "ARTIKEL SUMBER:
TAJUK: \"\"\"" . substr($source_title, 0, 300) . "\"\"\"
RINGKASAN: \"\"\"" . substr($source_excerpt, 0, 500) . "\"\"\"
KATA KUNCI: \"\"\"" . substr($kw_str, 0, 300) . "\"\"\"
KANDUNGAN (MARKDOWN):
\"\"\"
" . substr($source_content, 0, 45000) . "
\"\"\"";

        $model = $settings['model_writer'] ?? 'openai/gpt-4o';
        $raw = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.6);

        if (is_wp_error($raw)) {
            return $raw;
        }

        $parsed = APCAI_AI_Client::extract_json($raw);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        if (isset($parsed['content_md'])) {
            $parsed['content_md'] = preg_replace('/^#\s+[^\n]+(?:\r?\n|$)/', '', trim($parsed['content_md']));
            $parsed['content_md'] = preg_replace('/\[(.*?)\]\(https?:\/\/(?:www\.)?example\.com[^\)]*\)/i', '$1', $parsed['content_md']);
        }

        return $parsed;
    }

    /**
     * Adaptasi Artikel ke Bahasa Indonesia (ID) dari EN/MS
     */
    public static function generate_indonesian_adaptation($source_title, $source_content, $source_excerpt = '', $source_keywords = []) {
        $settings = get_option('apcai_settings', []);
        $site_name = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $brand_voice = !empty($settings['brand_voice']) ? $settings['brand_voice'] : '';

        $alias_block = class_exists('APCAI_Brand') ? APCAI_Brand::prompt_block($site_name, strlen($source_title) + 37) : '';
        $system_prompt = "{$alias_block}Anda adalah Senior Content Strategist & Copywriter Bahasa Indonesia profesional mewakili {$site_name}.
Tugas: Adaptasikan artikel ke dalam BAHASA INDONESIA yang mengalir, lugas, ramah SEO, dan profesional ({$brand_voice}).
Gunakan kata 'Cara', BUKAN 'Panduan'. Dilarang menggunakan pemisah garis mendatar (---) atau pembuka klise.

Format Output WAJIB JSON murni:
{
  \"title\": \"Judul Bahasa Indonesia yang memikat\",
  \"slug\": \"slug-artikel-indonesia\",
  \"seo_title\": \"SEO Title Tag (maks 60 karakter)\",
  \"seo_description\": \"Meta deskripsi persuasif (maks 155 karakter)\",
  \"excerpt\": \"Ringkasan artikel 2-3 kalimat\",
  \"keywords\": [\"kata kunci 1\", \"kata kunci 2\", \"kata kunci 3\"],
  \"content_md\": \"Konten lengkap dalam Markdown...\"
}";

        $kw_str = is_array($source_keywords) ? implode(", ", $source_keywords) : (string)$source_keywords;
        $user_prompt = "ARTIKEL SUMBER:\nJUDUL: \"\"\"" . substr($source_title, 0, 300) . "\"\"\"\nKONTEN:\n\"\"\"\n" . substr($source_content, 0, 45000) . "\n\"\"\"";

        $model = $settings['model_writer'] ?? 'openai/gpt-4o';
        $raw = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.6);
        if (is_wp_error($raw)) return $raw;

        $parsed = APCAI_AI_Client::extract_json($raw);
        if (is_wp_error($parsed)) return $parsed;

        if (isset($parsed['content_md'])) {
            $parsed['content_md'] = preg_replace('/^#\s+[^\n]+(?:\r?\n|$)/', '', trim($parsed['content_md']));
        }
        return $parsed;
    }

    /**
     * Helper Router Adaptasi Multi-Bahasa Universal (ID / EN / MS)
     */
    public static function generate_adaptation(string $target_lang, string $source_title, string $source_content, string $source_excerpt = '', array|string $source_keywords = []): array|WP_Error {
        switch ($target_lang) {
            case 'ms':
                return self::generate_malay_adaptation($source_title, $source_content, $source_excerpt, $source_keywords);
            case 'en':
                return self::generate_english_adaptation($source_title, $source_content, $source_excerpt, $source_keywords);
            case 'id':
            default:
                return self::generate_indonesian_adaptation($source_title, $source_content, $source_excerpt, $source_keywords);
        }
    }

    /** v1.6.6: normalisasi daftar keyword dari AI (array atau string koma). */
    public static function normalize_keyword_list($raw): array {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $item = $item['keyword'] ?? $item['term'] ?? '';
            }
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
                if (count($out) >= 10) break;
            }
        }
        return $out;
    }

    /**
     * Konversi Markdown ke HTML ramah WordPress Gutenberg / Classic (Termasuk Render Tabel & Bebas Garis Mendatar)
     */
    public static function markdown_to_html($md) {
        // 1. Ganti heading "Kesimpulan" atau "Penutup" klise menjadi lebih berorientasi aksi nyata
        $md = preg_replace('/^(#{2,4})\s*(?:Kesimpulan|Penutup)\b/im', '$1 Langkah Praktis Selanjutnya', $md);

        // 2. Normalisasi kata "Panduan" pada heading menjadi "Cara"
        $md = preg_replace('/^(#{1,4})\s*Panduan\s+(?:Lengkap\s+|Praktis\s+|Mudah\s+)?Cara\b/imu', '$1 Cara', $md);
        $md = preg_replace('/^(#{1,4})\s*Panduan\s+(?:Lengkap|Praktis|Mudah|Pemula|Terbaru)?\s*/imu', '$1 Cara ', $md);
        $md = preg_replace('/^(#{1,4})\s*Panduan\b/imu', '$1 Cara', $md);

        $lines = explode("\n", $md);
        $html = '';
        $open_list = null;   // 'ul' | 'ol' | null
        $table_buffer = [];
        $code_buffer = [];
        $in_code = false;
        $code_lang = '';
        $quote_buffer = [];
        $list_stack = [];   // stack of ['tag'=>'ul|ol','indent'=>int]
        $last_item_indent = 0;

        $flush_table = function() use (&$html, &$table_buffer) {
            if (!empty($table_buffer)) {
                $html .= self::render_markdown_table($table_buffer);
                $table_buffer = [];
            }
        };
        $close_list = function() use (&$html, &$open_list, &$list_stack, &$last_item_indent) {
            while (!empty($list_stack)) {
                $tag = array_pop($list_stack)['tag'];
                $html .= "</{$tag}>\n";
            }
            $open_list = null;
            $last_item_indent = 0;
        };
        $flush_quote = function() use (&$html, &$quote_buffer) {
            if (!empty($quote_buffer)) {
                $inner = self::markdown_to_html(implode("\n", $quote_buffer));
                $html .= '<blockquote style="border-left:4px solid #cbd5e1;padding-left:18px;margin:18px 0;color:#475569;">' . $inner . "</blockquote>\n";
                $quote_buffer = [];
            }
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);

            // Fence kode ```php ... ``` — dijangan diproses inline markdown.
            if (preg_match('/^\s*```\s*([\w+-]*)\s*$/', $line, $m)) {
                if ($in_code) {
                    $lang_class = $code_lang !== '' ? ' class="language-' . esc_attr($code_lang) . '"' : '';
                    $html .= '<pre><code' . $lang_class . '>' . esc_html(implode("\n", $code_buffer)) . "</code></pre>\n";
                    $code_buffer = [];
                    $in_code = false;
                    $code_lang = '';
                } else {
                    $flush_table(); $close_list(); $flush_quote();
                    $in_code = true;
                    $code_lang = strtolower($m[1] ?? '');
                }
                continue;
            }
            if ($in_code) {
                $code_buffer[] = $line; // preserve indent asli
                continue;
            }

            // Baris tabel Markdown
            if (!empty($trimmed) && str_starts_with($trimmed, '|') && str_ends_with($trimmed, '|')) {
                $close_list(); $flush_quote();
                $table_buffer[] = $trimmed;
                continue;
            }
            $flush_table();

            // Blockquote (> ...), termasuk nested '>>' dan lanjutan tanpa '>'
            if (preg_match('/^>\s?(.*)$/', $line, $m)) {
                $close_list();
                $quote_buffer[] = $m[1];
                continue;
            }
            $flush_quote();

            if ($trimmed === '') {
                $close_list();
                continue;
            }

            // Garis mendatar
            if (preg_match('/^[-*_]{3,}$/', $trimmed) || preg_match('/^<hr\s*\/?>$/i', $trimmed)) {
                $close_list();
                continue;
            }

            // Headings
            if (preg_match('/^(#{1,6})\s+(.*)$/', $trimmed, $m)) {
                $close_list();
                $level = strlen($m[1]);
                $html .= "<h{$level}>" . self::format_inline_markdown($m[2]) . "</h{$level}>\n";
                continue;
            }

            // List: bullet (-, *, +) atau ordered (1., 2.) dengan indentasi nested.
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $m)) {
                $indent = strlen($m[1]);
                $marker = $m[2];
                $wanted = ctype_digit($marker[0]) ? 'ol' : 'ul';

                if (empty($list_stack)) {
                    $html .= "<{$wanted}>\n";
                    $list_stack[] = ['tag' => $wanted, 'indent' => $indent];
                } elseif ($indent < $last_item_indent) {
                    // Kembali ke level induk: tutup hanya level yang lebih dalam.
                    while (count($list_stack) > 1 && end($list_stack)['indent'] > $indent) {
                        $tag = array_pop($list_stack)['tag'];
                        $html .= "</{$tag}>\n";
                    }
                    $top = end($list_stack);
                    if ($top['tag'] !== $wanted) {
                        $html .= "</{$top['tag']}>\n<{$wanted}>\n";
                        array_pop($list_stack);
                        $list_stack[] = ['tag' => $wanted, 'indent' => $indent];
                    }
                } elseif ($indent > $last_item_indent) {
                    // Anak dari item sebelumnya.
                    $html .= "<{$wanted}>\n";
                    $list_stack[] = ['tag' => $wanted, 'indent' => $indent];
                } else {
                    // Level sama: ganti tag jika jenis list berubah.
                    $top = end($list_stack);
                    if ($top['tag'] !== $wanted) {
                        $html .= "</{$top['tag']}>\n<{$wanted}>\n";
                        array_pop($list_stack);
                        $list_stack[] = ['tag' => $wanted, 'indent' => $indent];
                    }
                }

                $open_list = $wanted;
                $last_item_indent = $indent;
                $html .= '<li>' . self::format_inline_markdown($m[3]) . "</li>\n";
                continue;
            }
            $close_list();

            // Image Markdown ![alt](url) — lebih spesifik dari link, diproses di inline.
            // Paragraph
            $para_text = self::format_inline_markdown($trimmed);
            if ($para_text === '---' || $para_text === '***' || $para_text === '___') {
                continue;
            }
            $html .= "<p>{$para_text}</p>\n";
        }

        $flush_quote();
        $flush_table();
        $close_list();

        if ($in_code) {
            $html .= '<pre><code>' . esc_html(implode("\n", $code_buffer)) . "</code></pre>\n";
        }

        return $html;
    }

    /**
     * Render Buffer Baris Markdown Table Menjadi HTML <table> yang Rapi dan Responsif
     */
    private static function render_markdown_table(array $lines): string {
        if (count($lines) < 2) {
            // Bukan tabel utuh, cetak per paragraf biasa
            $res = '';
            foreach ($lines as $l) {
                $res .= "<p>" . self::format_inline_markdown($l) . "</p>\n";
            }
            return $res;
        }

        $headers = [];
        $alignments = [];
        $rows = [];
        $parsed_header = false;

        foreach ($lines as $idx => $line) {
            $line_content = trim($line, "|\t ");
            $cols = array_map('trim', explode('|', $line_content));

            // Cek apakah baris pemisah (misal: | :--- | :--- |)
            $is_separator = true;
            $current_aligns = [];
            foreach ($cols as $col) {
                if (preg_match('/^:?-+:?$/', $col)) {
                    $align = 'left';
                    if (str_starts_with($col, ':') && str_ends_with($col, ':')) {
                        $align = 'center';
                    } elseif (str_ends_with($col, ':')) {
                        $align = 'right';
                    }
                    $current_aligns[] = $align;
                } else {
                    $is_separator = false;
                    break;
                }
            }

            if ($is_separator) {
                $alignments = $current_aligns;
                continue;
            }

            if (!$parsed_header) {
                $headers = $cols;
                $parsed_header = true;
            } else {
                $rows[] = $cols;
            }
        }

        if (empty($headers)) {
            return '';
        }

        $html = "<div class=\"apcai-table-responsive\" style=\"overflow-x:auto;margin:24px 0;\">\n";
        $html .= "<table style=\"width:100%;border-collapse:collapse;margin:0;font-size:15px;line-height:1.6;border:1px solid #e2e8f0;\">\n";

        // Render thead
        $html .= "  <thead>\n    <tr style=\"background-color:#f8fafc;\">\n";
        foreach ($headers as $i => $h) {
            $align = $alignments[$i] ?? 'left';
            $h_fmt = self::format_inline_markdown($h);
            $html .= "      <th style=\"border:1px solid #cbd5e1;padding:12px 14px;text-align:{$align};font-weight:600;color:#1e293b;\">{$h_fmt}</th>\n";
        }
        $html .= "    </tr>\n  </thead>\n";

        // Render tbody
        $html .= "  <tbody>\n";
        foreach ($rows as $r_idx => $row) {
            $bg = ($r_idx % 2 === 1) ? 'background-color:#fdfdfd;' : 'background-color:#ffffff;';
            $html .= "    <tr style=\"{$bg}\">\n";
            foreach ($headers as $i => $h) {
                $cell = $row[$i] ?? '';
                $align = $alignments[$i] ?? 'left';
                $cell_fmt = self::format_inline_markdown($cell);
                $html .= "      <td style=\"border:1px solid #e2e8f0;padding:10px 14px;text-align:{$align};color:#334155;\">{$cell_fmt}</td>\n";
            }
            $html .= "    </tr>\n";
        }
        $html .= "  </tbody>\n";
        $html .= "</table>\n</div>\n";

        return $html;
    }

    private static function format_inline_markdown($text) {
        // Lindani kode inline `...` dari pemrosesan bold/link.
        $code_placeholders = [];
        $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$code_placeholders) {
            $key = 'APCAICODE' . count($code_placeholders) . 'END';
            $code_placeholders[$key] = '<code>' . esc_html($m[1]) . '</code>';
            return $key;
        }, $text);

        $text = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace('/\*([^\*]+)\*/', '<em>$1</em>', $text);

        $home_host = wp_parse_url(home_url(), PHP_URL_HOST);

        // 1. Gambar ![alt](url) — diproses SEBELUM link agar tidak render sebagai <a>.
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)/', function ($m) use ($home_host) {
            $alt = esc_attr($m[1]);
            $url = esc_url($m[2]);
            $title = !empty($m[3]) ? ' title="' . esc_attr($m[3]) . '"' : '';
            return '<img src="' . $url . '" alt="' . $alt . '"' . $title . ' loading="lazy" style="max-width:100%;height:auto;">';
        }, $text);

        // 2. Link [text](url) — anchor WAJIB di-escape (v1.6.2: stored XSSvia anchor).
        $text = preg_replace_callback('/\[([^\]]*)\]\(([^)\s]+)\)/', function ($m) use ($home_host) {
            $anchor   = esc_html($m[1]);
            $url      = esc_url($m[2]);
            $url_host = wp_parse_url($url, PHP_URL_HOST);

            if (empty($url_host) || $url_host === $home_host) {
                return '<a href="' . $url . '">' . $anchor . '</a>';
            }
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $anchor . '</a>';
        }, $text);

        // Kembalikan kode inline yang dilindani.
        if (!empty($code_placeholders)) {
            $text = str_replace(array_keys($code_placeholders), array_values($code_placeholders), $text);
        }

        return $text;
    }

    /**
     * Validasi payload artikel dari AI agar tidak pernah mempublish halaman kosong
     * (mis. saat respons model terpotong dan extract_json menangkap array acak).
     *
     * @return string|WP_Error Markdown yang valid, atau WP_Error bila tidak layak publish.
     */
    private static function extract_valid_article_markdown($data) {
        if (!is_array($data)) {
            return new WP_Error('ai_invalid_payload', 'Respons AI tidak valid (bukan objek artikel). Silakan generate ulang.');
        }

        $content = $data['content_md'] ?? '';
        if (!is_string($content) || trim($content) === '') {
            return new WP_Error('ai_empty_content', 'AI tidak mengembalikan isi artikel. Publikasi dibatalkan agar tidak ada halaman kosong.');
        }

        $words = str_word_count(strip_tags($content));
        if ($words < 50) {
            return new WP_Error('ai_truncated_content', 'Isi artikel hanya ' . $words . ' kata (kemungkinan respons AI terpotong). Publikasi dibatalkan.');
        }

        return $content;
    }

    /**
     * Simpan Artikel ke wp_posts dan catat relasi tabel terpisah
     */
    public static function save_article($data, $language, $translation_of = 0, $topic_id = 0, $post_status = '', $category_id = 1, $funnel_stage = 'tofu') {
        global $wpdb;
        $settings = get_option('apcai_settings', []);
        $table_rel = APCAI_DB::table_posts_meta();

        if (empty($post_status)) {
            $post_status = $settings['post_status'] ?? 'publish';
        }

        $cat_id = absint($category_id ?: ($settings['post_category'] ?? 1));
        $funnel_stage = strtolower(trim($funnel_stage));
        if (!in_array($funnel_stage, ['tofu', 'mofu', 'bofu'], true)) {
            $funnel_stage = 'tofu';
        }

        $title = sanitize_text_field($data['title'] ?? 'Untitled Article');
        if ($language === 'id') {
            $title = self::sanitize_indonesian_title($title);
        }
        $slug = sanitize_title($data['slug'] ?? $title);

        $raw_md = self::extract_valid_article_markdown($data);
        if (is_wp_error($raw_md)) {
            return $raw_md;
        }
        // Enforce internal link silo dan home brand link sebelum render ke HTML
        $linking = self::get_internal_link_context($cat_id, $funnel_stage);
        $raw_md = self::enforce_internal_links($raw_md, $linking, $funnel_stage);

        $html_content = self::markdown_to_html($raw_md);
        $excerpt = sanitize_textarea_field($data['excerpt'] ?? '');

        $author_id = absint($settings['post_author'] ?? 1);

        $postarr = [
            'post_title'    => $title,
            'post_name'     => $slug,
            'post_content'  => $html_content,
            'post_excerpt'  => $excerpt,
            'post_status'   => $post_status,
            'post_author'   => $author_id,
            'post_category' => [$cat_id],
            'post_type'     => 'post',
        ];

        $post_id = wp_insert_post($postarr);
        if (is_wp_error($post_id) || !$post_id) {
            return new WP_Error('insert_failed', 'Gagal membuat post di WordPress.');
        }

        // v1.6.2: dulu post_modified sengaja dimaju 15-45 menit ("simulasi organik"),
        // sehingga artikel tampak diubah di masa depan. Sekarang revisi ditempatkan
        // 1-5 menit SEBELUM waktu sekarang dan tidak pernah melebihi post_date + jeda wajar.
        $now_ts = current_time('timestamp');
        $post_date_ts = isset($postarr['post_date']) ? strtotime($postarr['post_date']) : $now_ts;
        $organic_jitter = rand(1 * 60, 5 * 60); // 1-5 menit setelah terbit
        $organic_mod_ts = min($now_ts, $post_date_ts + $organic_jitter);
        $formatted_mod = date_i18n('Y-m-d H:i:s', $organic_mod_ts);
        $formatted_mod_gmt = gmdate('Y-m-d H:i:s', $organic_mod_ts);

        $wpdb->update($wpdb->posts, [
            'post_modified'     => $formatted_mod,
            'post_modified_gmt' => $formatted_mod_gmt,
        ], ['ID' => $post_id]);
        clean_post_cache($post_id);

        $word_count = str_word_count(strip_tags($html_content));

        // Format Tag / Keywords: Huruf Besar di Awal Kata (Title Case)
        $raw_keywords = $data['keywords'] ?? [];
        $formatted_keywords = [];
        if (!empty($raw_keywords) && is_array($raw_keywords)) {
            foreach ($raw_keywords as $kw) {
                $kw = trim($kw);
                if (!empty($kw)) {
                    $formatted_keywords[] = mb_convert_case($kw, MB_CASE_TITLE, 'UTF-8');
                }
            }
        } elseif (is_string($raw_keywords)) {
            $parts = explode(',', $raw_keywords);
            foreach ($parts as $p) {
                $p = trim($p);
                if (!empty($p)) {
                    $formatted_keywords[] = mb_convert_case($p, MB_CASE_TITLE, 'UTF-8');
                }
            }
        }

        // v1.6.6: simpan entity & semantic keyword sebagai meta terpisah; kolom
        // keywords tetap berisi array lama agar backward-compatible.
        $entity_kw   = self::normalize_keyword_list($data['entity_keywords'] ?? []);
        $semantic_kw = self::normalize_keyword_list($data['semantic_keywords'] ?? []);
        update_post_meta($post_id, '_apcai_entity_keywords', wp_json_encode($entity_kw));
        update_post_meta($post_id, '_apcai_semantic_keywords', wp_json_encode($semantic_kw));
        if (!empty($data['_apcai_keyword_coverage'])) {
            update_post_meta($post_id, '_apcai_keyword_coverage', $data['_apcai_keyword_coverage']);
        }

        $kw_json = !empty($formatted_keywords) ? wp_json_encode($formatted_keywords) : '';

        $seo_title = sanitize_text_field($data['seo_title'] ?? $title);
        if ($language === 'id') {
            $seo_title = self::sanitize_indonesian_title($seo_title);
        }

        // Simpan ke tabel relasi terpisah
        $wpdb->insert($table_rel, [
            'post_id'         => $post_id,
            'category_id'     => $cat_id,
            'funnel_stage'    => $funnel_stage,
            'translation_of'  => $translation_of,
            'language'        => $language,
            'topic_id'        => $topic_id,
            'seo_title'       => $seo_title,
            'seo_description' => sanitize_text_field($data['seo_description'] ?? $excerpt),
            'keywords'        => $kw_json,
            'word_count'      => $word_count,
            'created_at'      => current_time('mysql'),
        ]);

        // Simpan meta standar Yoast / RankMath
        update_post_meta($post_id, '_apcai_language', $language);
        update_post_meta($post_id, '_apcai_funnel_stage', $funnel_stage);
        update_post_meta($post_id, '_apcai_translation_of', $translation_of);
        if (!empty($seo_title)) {
            update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
            update_post_meta($post_id, 'rank_math_title', $seo_title);
        }
        if (!empty($data['seo_description'])) {
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $data['seo_description']);
            update_post_meta($post_id, 'rank_math_description', $data['seo_description']);
        }

        // Auto Input Frasa Kunci Utama (Focus Keyphrase) Yoast SEO & Rank Math
        $focus_kw = '';
        if ($topic_id > 0) {
            $t_topics = APCAI_DB::table_topics();
            $topic_row = $wpdb->get_row($wpdb->prepare("SELECT primary_keyword FROM {$t_topics} WHERE id = %d", $topic_id));
            if ($topic_row && !empty($topic_row->primary_keyword)) {
                $focus_kw = trim($topic_row->primary_keyword);
            }
        }
        if (empty($focus_kw) && !empty($data['focus_keyword'])) {
            $focus_kw = sanitize_text_field($data['focus_keyword']);
        } elseif (empty($focus_kw) && !empty($formatted_keywords[0])) {
            $focus_kw = $formatted_keywords[0];
        }

        // Proteksi jika keyword terdeteksi broad brand name
        $brand_clean = strtolower(trim($settings['brand_name'] ?? ''));
        if (!empty($brand_clean) && str_contains(strtolower($focus_kw), $brand_clean)) {
            $focus_kw = '';
        }

        if (empty($focus_kw) && !empty($title)) {
            $focus_kw = APCAI_SEO_Helper::extract_focus_keyword_from_title($title);
        }

        if (!empty($focus_kw)) {
            // Alur Revisi Editorial Alami: Edit & save setelah terbit (+15 s/d 45 menit)
            APCAI_SEO_Helper::apply_natural_editorial_revision($post_id, $focus_kw, 15, 45);
        }

        // Filter Tag: Wajib Broad (1-3 kata) & Cek Tidak Boleh Kembar dengan Keyword Post (Anti-Kanibalisasi)
        // Saklar on/off penambahan tag otomatis (default: NONAKTIF untuk mencegah ledakan tag/spam).
        // Generate konten copywriting untuk tag yang sudah ada tetap berjalan lewat Tag Copywriting Hub.
        $auto_add_tags_enabled = (($settings['enable_auto_tags'] ?? '0') === '1');
        if ($auto_add_tags_enabled && !empty($formatted_keywords)) {
            $safe_broad_tags = [];
            foreach ($formatted_keywords as $t_candidate) {
                $t_clean = trim($t_candidate);
                if (empty($t_clean)) continue;

                // Batasi tag agar tetap broad (1-3 kata)
                $w_parts = array_values(array_filter(explode(' ', $t_clean)));
                if (count($w_parts) > 3) {
                    $t_clean = implode(' ', array_slice($w_parts, 0, 3));
                }

                // Cek kemiripan dengan keyword post: jika mirip >= 70%, skip agar tidak bentrok
                if (!empty($focus_kw) && APCAI_SEO_Helper::calculate_keyword_similarity($t_clean, $focus_kw) >= 0.70) {
                    continue;
                }
                $safe_broad_tags[] = $t_clean;
            }

            // Kebijakan Cerdas Batas Tag & Reuse Tag Existing (Maksimal 400 Tag di Database)
            if (!empty($safe_broad_tags)) {
                $total_existing_tags_count = wp_count_terms(['taxonomy' => 'post_tag', 'hide_empty' => false]);
                if (is_wp_error($total_existing_tags_count)) {
                    $total_existing_tags_count = 0;
                }

                // Jika total tag sudah >= 400, prioritaskan HANYA memakai tag yang sudah ada
                if ($total_existing_tags_count >= 400) {
                    $reusable_tags = [];
                    foreach ($safe_broad_tags as $cand) {
                        $existing_term = get_term_by('name', $cand, 'post_tag');
                        if ($existing_term) {
                            $reusable_tags[] = $existing_term->name;
                        }
                    }
                    // Jika tidak ada yang cocok sama sekali, cari tag existing yang paling relevan (substring match)
                    if (empty($reusable_tags)) {
                        $recent_all_tags = get_terms([
                            'taxonomy'   => 'post_tag',
                            'hide_empty' => false,
                            'number'     => 100,
                            'orderby'    => 'count',
                            'order'      => 'DESC',
                        ]);
                        if (!empty($recent_all_tags) && !is_wp_error($recent_all_tags)) {
                            foreach ($recent_all_tags as $ext_tag) {
                                if (stripos($title, $ext_tag->name) !== false || (!empty($focus_kw) && stripos($ext_tag->name, $focus_kw) !== false)) {
                                    $reusable_tags[] = $ext_tag->name;
                                    if (count($reusable_tags) >= 3) break;
                                }
                            }
                        }
                    }
                    if (!empty($reusable_tags)) {
                        wp_set_post_tags($post_id, array_unique($reusable_tags), true);
                    }
                } else {
                    // Di bawah 400 tag: bisa tambahkan tag broad baru
                    wp_set_post_tags($post_id, array_unique($safe_broad_tags), true);
                }
            }
        }

        // Auto Download / Set Featured Image (WebP Compressed & Anti-Empty-Image Multi-Tier)
        $auto_thumb = $settings['auto_thumbnail'] ?? '1';
        if (!empty($auto_thumb) && $auto_thumb !== '0' && class_exists('APCAI_Image_Manager')) {
            $cat_obj = get_category($cat_id);
            $cat_name = $cat_obj ? $cat_obj->name : '';
            APCAI_Image_Manager::attach_featured_image_robust(
                $post_id,
                $title,
                is_array($data['keywords'] ?? null) ? $data['keywords'] : [],
                $excerpt ?: $title,
                $translation_of,
                $cat_name
            );
        }

        // Instant Indexing Auto Ping (IndexNow & Google WebSub) jika status artikel publish
        if ($post_status === 'publish' && class_exists('APCAI_Indexer')) {
            $permalink = get_permalink($post_id);
            if ($permalink) {
                APCAI_Indexer::ping_all($permalink, $post_id);
            }
        }

        return $post_id;
    }
}
