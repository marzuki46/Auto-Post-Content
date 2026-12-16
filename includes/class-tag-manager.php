<?php
defined('ABSPATH') || exit;

class APCAI_Tag_Manager {

    /**
     * Guard re-entrancy: wp_update_term() internal memicu ulang hook edited_post_tag.
     * Tanpa guard ini, save_tag_edit_fields() -> wp_update_term() -> save_tag_edit_fields()
     * berulang tanpa henti sampai memori habis.
     */
    private static $internal_term_update = false;

    /** v1.6.3: mencegah konten tag tampil dua kali (filter deskripsi + loop_end). */
    private static $content_already_rendered = false;

    const TAG_FAIL_META   = '_apcai_tag_gen_error';     // term meta: jumlah kegagalan beruntun + waktu
    const TAG_FAIL_LIMIT  = 3;                          // setelah 3 gagal, tag dilewati
    const TAG_FAIL_TTL    = 86400;                      // 24 jam sebelum dicoba lagi

    /**
     * Catat hasil generate copywriting ke tabel log (sukses maupun gagal).
     */
    private static function log_copywriting($status, $message, array $context = []) {
        if (class_exists('APCAI_DB')) {
            APCAI_DB::log('tag_copywriting', $status, $message, $context);
        }
    }

    /**
     * Circuit breaker per tag: setelah N kegagalan beruntun, lewati tag ini
     * sampai TTL habis. Mencegah tag yang sama dicoba terus setiap 10 menit.
     */
    private static function tag_is_cooling_down($tag_id) {
        $state = get_term_meta($tag_id, self::TAG_FAIL_META, true);
        if (!is_array($state) || empty($state['count']) || empty($state['last_at'])) {
            return false;
        }
        if ((time() - (int) $state['last_at']) >= self::TAG_FAIL_TTL) {
            delete_term_meta($tag_id, self::TAG_FAIL_META);
            return false;
        }
        return (int) $state['count'] >= self::TAG_FAIL_LIMIT;
    }

    private static function tag_record_failure($tag_id) {
        $state = get_term_meta($tag_id, self::TAG_FAIL_META, true);
        if (!is_array($state)) {
            $state = ['count' => 0, 'last_at' => 0];
        }
        // Reset hitungan jika gagal terakhir sudah lebih dari TTL.
        if ((time() - (int) $state['last_at']) >= self::TAG_FAIL_TTL) {
            $state = ['count' => 0, 'last_at' => 0];
        }
        $state['count']   = (int) $state['count'] + 1;
        $state['last_at'] = time();
        update_term_meta($tag_id, self::TAG_FAIL_META, $state);
        return $state;
    }

    private static function tag_clear_failure($tag_id) {
        delete_term_meta($tag_id, self::TAG_FAIL_META);
    }

    /** Link edit/archive untuk pesan log. */
    private static function tag_log_links($tag_id, $tag_name) {
        $tag_term = get_term($tag_id, 'post_tag');
        $tag_url  = ($tag_term && !is_wp_error($tag_term)) ? get_term_link($tag_term) : '';
        $out = '';
        if (!empty($tag_url) && !is_wp_error($tag_url)) {
            $out .= " • <a href='" . esc_url($tag_url) . "' target='_blank' style='color:#2563eb;text-decoration:underline;'>View Tag Archive &rarr;</a>";
        }
        $edit_url = get_edit_term_link($tag_id, 'post_tag');
        if (!empty($edit_url)) {
            $out .= " • <a href='" . esc_url($edit_url) . "' target='_blank' style='color:#64748b;text-decoration:underline;'>Edit &rarr;</a>";
        }
        return $out;
    }

    public static function init() {
        // Frontend Hooks: Tampilkan konten copywriting tag di bawah daftar post
        add_action('loop_end', [__CLASS__, 'render_tag_content_below_posts']);
        add_shortcode('apcai_tag_content', [__CLASS__, 'shortcode_tag_content']);

        // Filter deskripsi arsip tag native agar selalu mengembalikan konten terformat lengkap jika tema memanggil tag_description() / the_archive_description()
        add_filter('tag_description', [__CLASS__, 'filter_tag_archive_description'], 20, 2);
        add_filter('get_the_archive_description', [__CLASS__, 'filter_the_archive_description'], 20, 1);

        // Izinkan HTML tags lengkap di term description WordPress (H2-H4, p, table, ul, li, strong, dll)
        remove_filter('pre_term_description', 'wp_filter_kses');
        remove_filter('term_description', 'wp_kses_data');

        // Frontend 301 Redirect untuk Tag yang telah dihapus
        add_action('template_redirect', [__CLASS__, 'handle_deleted_tag_redirect']);

        // Admin Hooks: Tambahkan form generator di edit tag native WordPress (Posts -> Tags)
        if (is_admin()) {
            add_action('post_tag_edit_form_fields', [__CLASS__, 'render_tag_edit_fields'], 10, 2);
            add_action('edited_post_tag', [__CLASS__, 'save_tag_edit_fields'], 10, 2);
            add_filter('manage_edit-post_tag_columns', [__CLASS__, 'add_tag_columns']);
            add_filter('manage_post_tag_custom_column', [__CLASS__, 'render_tag_column'], 10, 3);
            add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_tag_scripts']);

            // AJAX Handlers
            add_action('wp_ajax_apcai_generate_tag_copywriting', [__CLASS__, 'ajax_generate_tag_copywriting']);
            add_action('wp_ajax_apcai_save_tag_copywriting', [__CLASS__, 'ajax_save_tag_copywriting']);
            add_action('wp_ajax_apcai_get_empty_tags', [__CLASS__, 'ajax_get_empty_tags']);
            add_action('wp_ajax_apcai_batch_generate_single_tag', [__CLASS__, 'ajax_batch_generate_single_tag']);
            add_action('wp_ajax_apcai_toggle_tag_schedule', [__CLASS__, 'ajax_toggle_tag_schedule']);

            // Tag Audit & Cleanup AJAX
            add_action('wp_ajax_apcai_load_tags_paged', [__CLASS__, 'ajax_load_tags_paged']);
            add_action('wp_ajax_apcai_analyze_tags_with_ai', [__CLASS__, 'ajax_analyze_tags_with_ai']);
            add_action('wp_ajax_apcai_bulk_delete_tags', [__CLASS__, 'ajax_bulk_delete_tags']);
        }
    }

    /**
     * Enqueue asset pendukung untuk edit tag WordPress & menu Tag Copywriting
     */
    public static function enqueue_tag_scripts($hook) {
        $screen = get_current_screen();
        $is_tag_screen = ($hook === 'term.php' || $hook === 'edit-tags.php') && ($screen && $screen->taxonomy === 'post_tag');
        $is_plugin_tag_page = (strpos($hook, 'apcai-tags') !== false);

        if ($is_tag_screen || $is_plugin_tag_page) {
            wp_enqueue_style('apcai-admin-style', APCAI_PLUGIN_URL . 'assets/css/admin.css', [], APCAI_VERSION);
            wp_enqueue_script('apcai-tag-script', APCAI_PLUGIN_URL . 'assets/js/tag-manager.js', ['jquery'], (string)filemtime(APCAI_PLUGIN_DIR . 'assets/js/tag-manager.js'), true);
            wp_localize_script('apcai-tag-script', 'apcai_tag_vars', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce'    => wp_create_nonce('apcai_tag_nonce'),
            ]);
        }

        // Yoast SEO Content Bridge untuk Taxonomy Term (Register Yoast Plugin Filter)
        if ($is_tag_screen) {
            add_action('admin_footer', [__CLASS__, 'render_yoast_seo_term_script_bridge'], 99);
        }
    }

    /**
     * JavaScript Bridge: Daftarkan plugin modifikasi konten langsung ke Yoast SEO (YoastSEO.app.registerPlugin)
     * Ini menjamin teks di textarea _apcai_tag_copywriting langsung dibaca mesin Yoast real-time!
     */
    public static function render_yoast_seo_term_script_bridge() {
        ?>
        <script type="text/javascript">
        (function() {
            function initYoastTagBridge() {
                if (typeof YoastSEO === 'undefined' || !YoastSEO.app || !YoastSEO.app.registerPlugin) {
                    setTimeout(initYoastTagBridge, 300);
                    return;
                }

                var APC_Yoast_Plugin = function() {
                    YoastSEO.app.registerPlugin('apcai_tag_copywriting_plugin', { status: 'ready' });
                    YoastSEO.app.registerModification('content', function(data) {
                        // Ambil konten dari textarea AI Tag Copywriting Hub
                        var apcContent = jQuery('#apcai_tag_copywriting').val();
                        if (apcContent && apcContent.trim().length > 0) {
                            return apcContent;
                        }
                        // Fallback ke textarea native description
                        var nativeDesc = jQuery('#description').val();
                        if (nativeDesc && nativeDesc.trim().length > 0) {
                            return nativeDesc;
                        }
                        return data;
                    }, 'apcai_tag_copywriting_plugin', 5);
                };

                new APC_Yoast_Plugin();
            }

            if (document.readyState === 'complete') {
                initYoastTagBridge();
            } else {
                window.addEventListener('load', initYoastTagBridge);
            }

            // Sync dua arah saat pengguna mengetik di textarea AI Tag Copywriting
            jQuery(document).on('input change', '#apcai_tag_copywriting', function() {
                var val = jQuery(this).val();
                var $desc = jQuery('#description');
                if ($desc.length && $desc.val() !== val) {
                    $desc.val(val).trigger('input').trigger('change');
                }
                if (typeof YoastSEO !== 'undefined' && YoastSEO.app && typeof YoastSEO.app.pluginReloaded === 'function') {
                    try {
                        YoastSEO.app.pluginReloaded('apcai_tag_copywriting_plugin');
                    } catch (e) {}
                }
            });
        })();
        </script>
        <?php
    }

    /**
     * Ambang batas kata minimum agar konten tag dianggap valid (bukan sekadar nama tag / deskripsi bawaan 1-3 kata)
     */
    const MIN_CONTENT_WORDS = 50;

    /**
     * Update deskripsi term native WordPress dengan bypass filter wp_filter_kses agar tag HTML (h2, p, table, ul, strong) tidak disunat
     */
    public static function update_term_description_safely(int $term_id, string $content): void {
        $kses_hooked = has_filter('pre_term_description', 'wp_filter_kses');
        if ($kses_hooked) {
            remove_filter('pre_term_description', 'wp_filter_kses');
        }

        self::$internal_term_update = true;
        try {
            wp_update_term($term_id, 'post_tag', [
                'description' => $content,
            ]);
        } finally {
            self::$internal_term_update = false;
            if ($kses_hooked) {
                add_filter('pre_term_description', 'wp_filter_kses');
            }
            self::invalidate_tag_cache();
        }
    }

    /** Invalidasi cache statistik/empty tags setelah konten tag berubah (v1.6.2). */
    public static function invalidate_tag_cache() {
        delete_transient('apcai_tags_stats_v2');
        delete_transient('apcai_empty_tags_v2');
    }

    /**
     * Ambil konten tag efektif: prioritaskan _apcai_tag_copywriting, fallback ke term description native
     */
    public static function get_effective_tag_content(int $term_id): string {
        $meta = (string)get_term_meta($term_id, '_apcai_tag_copywriting', true);
        if (!empty(trim($meta))) {
            return $meta;
        }
        $term = get_term($term_id, 'post_tag');
        if ($term && !is_wp_error($term) && !empty(trim((string)$term->description))) {
            return (string)$term->description;
        }
        return '';
    }

    /**
     * Cek apakah konten tag sudah memenuhi standar minimum kata
     */
    public static function is_valid_content(string $content): bool {
        return str_word_count(strip_tags($content)) >= self::MIN_CONTENT_WORDS;
    }

    /**
     * Ambil statistik tag keseluruhan
     */
    public static function get_tags_stats(): array {
        $cached = get_transient('apcai_tags_stats_v2');
        if (is_array($cached)) {
            return $cached;
        }

        $tags = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
        ]);

        if (empty($tags) || is_wp_error($tags)) {
            return ['total' => 0, 'filled' => 0, 'empty' => 0];
        }

        $total  = count($tags);
        $filled = 0;
        foreach ($tags as $t) {
            $content = self::get_effective_tag_content($t->term_id);
            if (self::is_valid_content($content)) {
                $filled++;
            }
        }

        $result = [
            'total'  => $total,
            'filled' => $filled,
            'empty'  => max(0, $total - $filled),
        ];
        set_transient('apcai_tags_stats_v2', $result, 5 * MINUTE_IN_SECONDS);
        return $result;
    }

    /**
     * Ambil daftar tag yang belum ada kontennya atau kurang dari ambang batas kata
     */
    public static function get_empty_tags(): array {
        $cached = get_transient('apcai_empty_tags_v2');
        if (is_array($cached)) {
            return $cached;
        }

        $tags = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
        ]);

        $empty = [];
        if (!empty($tags) && !is_wp_error($tags)) {
            foreach ($tags as $t) {
                $content = self::get_effective_tag_content($t->term_id);
                if (!self::is_valid_content($content)) {
                    $empty[] = [
                        'id'    => $t->term_id,
                        'name'  => $t->name,
                        'count' => $t->count,
                    ];
                }
            }
        }
        set_transient('apcai_empty_tags_v2', $empty, 5 * MINUTE_IN_SECONDS);
        return $empty;
    }

    /**
     * Kolom status copywriting di daftar tag (Posts -> Tags)
     */
    public static function add_tag_columns($columns) {
        $columns['apcai_copywriting'] = APCAI_I18n::t('AI Copywriting Hub', 'AI Copywriting Hub');
        return $columns;
    }

    public static function render_tag_column($content, $column_name, $term_id) {
        if ($column_name === 'apcai_copywriting') {
            $effective_content = self::get_effective_tag_content($term_id);
            $word_count = !empty($effective_content) ? str_word_count(strip_tags($effective_content)) : 0;

            if ($word_count >= self::MIN_CONTENT_WORDS) {
                $lang = strtoupper(get_term_meta($term_id, '_apcai_tag_lang', true) ?: 'ID');
                $funnel = strtoupper(get_term_meta($term_id, '_apcai_tag_funnel', true) ?: 'MOFU');
                $storage = get_term_meta($term_id, '_apcai_tag_storage_target', true) ?: 'both';
                $loc_label = match($storage) {
                    'default' => 'WP Deskripsi',
                    'hub'     => 'AI Hub',
                    default   => 'Dual Sync',
                };
                return '<span class="apcai-badge apcai-badge-green">Aktif (' . $word_count . ' kata | ' . $loc_label . ')</span>';
            } elseif ($word_count > 0) {
                return '<span class="apcai-badge apcai-badge-amber">⚠️ Kurang Panjang (' . $word_count . ' kata)</span>';
            }
            return '<span class="apcai-badge" style="background:#f1f5f9;color:#94a3b8;">Belum Ada</span>';
        }
        return $content;
    }

    /**
     * Render Form Generator di Halaman Edit Tag Native WordPress
     */
    public static function render_tag_edit_fields($term, $taxonomy) {
        $content = self::get_effective_tag_content($term->term_id);
        $lang    = get_term_meta($term->term_id, '_apcai_tag_lang', true) ?: 'id';
        $length  = get_term_meta($term->term_id, '_apcai_tag_length', true) ?: 'medium';
        $funnel  = get_term_meta($term->term_id, '_apcai_tag_funnel', true) ?: 'mofu';
        $storage = get_term_meta($term->term_id, '_apcai_tag_storage_target', true) ?: 'both';
        ?>
        <tr class="form-field apcai-tag-section">
            <th scope="row" valign="top">
                <label style="font-weight:700;color:#0f172a;display:flex;align-items:center;gap:6px;">
                    ✨ AI Tag Copywriting Hub (Silo MOFU)
                </label>
            </th>
            <td>
                <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:20px;max-width:850px;">
                    <p style="margin-top:0;font-size:13px;color:#475569;line-height:1.6;">
                        <strong>Strategi Funnel Tag (MOFU):</strong> Halaman tag adalah jembatan pertimbangan (MOFU) antara edukasi (TOFU) dan halaman jualan (BOFU).
                        Anda dapat memilih menyimpan copywriting ini di <strong>Deskripsi Bawaan WordPress (Default)</strong>, di <strong>AI Tag Copywriting Hub (Bawah Postingan)</strong>, atau <strong>Keduanya (Sinkron)</strong>.
                    </p>

                    <div style="display:grid;grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));gap:14px;margin-bottom:16px;">
                        <div>
                            <label style="font-weight:600;font-size:12px;color:#334155;display:block;margin-bottom:4px;">Lokasi Target Simpan:</label>
                            <select name="apcai_tag_storage_target" id="apcai_tag_storage_target" class="apcai-select" style="width:100%;">
                                <option value="both" <?php selected($storage, 'both'); ?>>🔄 Keduanya (Deskripsi WP + Hub MOFU) [Rekomendasi]</option>
                                <option value="default" <?php selected($storage, 'default'); ?>>📝 Default WordPress Saja (Deskripsi Tag)</option>
                                <option value="hub" <?php selected($storage, 'hub'); ?>>✨ AI Tag Copywriting Hub Saja (Silo MOFU)</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight:600;font-size:12px;color:#334155;display:block;margin-bottom:4px;">Bahasa Konten:</label>
                            <select id="apcai_tag_lang" class="apcai-select" style="width:100%;">
                                <option value="id" <?php selected($lang, 'id'); ?>>🇮🇩 Bahasa Indonesia (ID)</option>
                                <option value="ms" <?php selected($lang, 'ms'); ?>>🇲🇾 Bahasa Melayu (MS)</option>
                                <option value="en" <?php selected($lang, 'en'); ?>>🇬🇧 English (EN)</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight:600;font-size:12px;color:#334155;display:block;margin-bottom:4px;">Target Panjang Konten:</label>
                            <select id="apcai_tag_length" class="apcai-select" style="width:100%;">
                                <option value="short" <?php selected($length, 'short'); ?>>Ringkas (300 - 500 kata)</option>
                                <option value="medium" <?php selected($length, 'medium'); ?>>Standar MOFU (600 - 900 kata)</option>
                                <option value="long" <?php selected($length, 'long'); ?>>Komprehensif (1000 - 1500 kata)</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-weight:600;font-size:12px;color:#334155;display:block;margin-bottom:4px;">Tahap Funnel:</label>
                            <select id="apcai_tag_funnel" class="apcai-select" style="width:100%;">
                                <option value="mofu" <?php selected($funnel, 'mofu'); ?>>MOFU (Pertimbangan / Solusi) [Rekomendasi]</option>
                                <option value="tofu" <?php selected($funnel, 'tofu'); ?>>TOFU (Edukasi Menyeluruh)</option>
                                <option value="bofu" <?php selected($funnel, 'bofu'); ?>>BOFU (Closing & Penawaran Langsung)</option>
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom:14px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                        <button type="button" id="btn-generate-tag-copywriting" class="apcai-btn apcai-btn-primary" data-tag-id="<?php echo esc_attr($term->term_id); ?>" data-tag-name="<?php echo esc_attr($term->name); ?>">
                            🚀 Generate Copywriting Tag dengan AI
                        </button>
                        <span id="tag-gen-status" style="font-size:13px;color:#64748b;"></span>
                    </div>

                    <div class="apcai-form-group" style="margin-bottom:0;">
                        <label style="font-weight:600;font-size:13px;color:#1e293b;display:block;margin-bottom:6px;">
                            Isi Copywriting Tag (HTML / Terformat):
                        </label>
                        <textarea name="_apcai_tag_copywriting" id="apcai_tag_copywriting" rows="12" class="apcai-textarea" style="width:100%;font-family:monospace;font-size:13px;"><?php echo esc_textarea($content); ?></textarea>
                        <div class="apcai-help" style="margin-top:6px;">
                            Bisa diedit manual kapan saja. Tag heading dijamin mulai dari <code>&lt;h2&gt;</code> ke bawah untuk memastikan standar <strong>1 H1 per Halaman</strong>. Frasa kunci Yoast SEO otomatis diatur sesuai nama tag.
                        </div>
                    </div>
                </div>
            </td>
        </tr>
        <?php
    }

    /**
     * Simpan Meta Tag saat tombol Update Tag di klik
     */
    public static function save_tag_edit_fields($term_id) {
        // Abaikan update yang berasal dari wp_update_term() internal plugin (cegah rekursi).
        if (self::$internal_term_update) {
            return;
        }

        // Hanya ubah target penyimpanan bila form memang mengirimkannya.
        // Hook ini juga terpicu oleh wp_update_term() dari alur AJAX/cron yang tidak
        // mengirim field tersebut; dulu nilai default 'both' menimpa pilihan user.
        if (isset($_POST['apcai_tag_storage_target'])) {
            $storage_target = sanitize_text_field(wp_unslash($_POST['apcai_tag_storage_target']));
            update_term_meta($term_id, '_apcai_tag_storage_target', $storage_target);
        } else {
            $storage_target = (string) get_term_meta($term_id, '_apcai_tag_storage_target', true);
            if ($storage_target === '') {
                $storage_target = 'both';
            }
        }

        if (isset($_POST['_apcai_tag_copywriting'])) {
            $content = self::enforce_single_h1(wp_unslash($_POST['_apcai_tag_copywriting']));
            
            if ($storage_target === 'hub' || $storage_target === 'both') {
                update_term_meta($term_id, '_apcai_tag_copywriting', $content);
            } else {
                delete_term_meta($term_id, '_apcai_tag_copywriting');
            }

            if ($storage_target === 'default' || $storage_target === 'both') {
                self::update_term_description_safely($term_id, $content);
            }
        }
        if (isset($_POST['apcai_tag_lang'])) {
            update_term_meta($term_id, '_apcai_tag_lang', sanitize_text_field($_POST['apcai_tag_lang']));
        }
        if (isset($_POST['apcai_tag_length'])) {
            update_term_meta($term_id, '_apcai_tag_length', sanitize_text_field($_POST['apcai_tag_length']));
        }
        if (isset($_POST['apcai_tag_funnel'])) {
            update_term_meta($term_id, '_apcai_tag_funnel', sanitize_text_field($_POST['apcai_tag_funnel']));
        }

        // Auto input ke Frasa Kunci Yoast SEO & Rank Math
        $term = get_term($term_id, 'post_tag');
        if ($term && !is_wp_error($term)) {
            APCAI_SEO_Helper::set_term_focus_keyword($term_id, $term->name, 'post_tag');
        }
    }

    /**
     * AI Generator Khusus Copywriting Tag (Mendukung Data Pengetahuan Perusahaan)
     */
    public static function generate_tag_copywriting(string $tag_name, string $lang = 'id', string $length = 'medium', string $funnel = 'mofu'): string|WP_Error {
        $settings  = get_option('apcai_settings', []);
        $site_name = !empty($settings['site_name']) ? $settings['site_name'] : get_bloginfo('name');
        $niche     = !empty($settings['niche']) ? $settings['niche'] : 'Umum';
        $brand_voice = !empty($settings['brand_voice']) ? $settings['brand_voice'] : 'Informatif, profesional, terpercaya';
        $site_url  = home_url('/');

        // Rentang kata
        $word_range = match ($length) {
            'short'  => '300 hingga 500 kata',
            'long'   => '1000 hingga 1500 kata',
            default  => '600 hingga 900 kata',
        };

        // Bahasa output & Aturan Ketat
        $lang_desc = match ($lang) {
            'ms'    => 'Bahasa Melayu standard baku (Malaysia/Nusantara)',
            'en'    => 'English (fluent, natural, authoritative)',
            default => 'Bahasa Indonesia yang mengalir, lugas, dan profesional',
        };

        $lang_strict_rule = "";
        if ($lang === 'en') {
            $lang_strict_rule = "7. CRITICAL LANGUAGE REQUIREMENT: The entire copywriting content, all headings (H2-H4), table headers/rows, and Call To Action MUST BE WRITTEN 100% IN STRICT FLUENT ENGLISH. Even if the tag name or related post titles are in Indonesian, explain and curate everything exclusively in natural English. Do NOT output Indonesian or Malay.";
        } elseif ($lang === 'ms') {
            $lang_strict_rule = "7. ARAHAN KETAT BAHASA MELAYU: Seluruh teks copywriting, tajuk bahagian, dan jadual WAJIB ditulis dalam Bahasa Melayu baku standard profesional.";
        } else {
            $lang_strict_rule = "7. ARAHAN BAHASA INDONESIA: Seluruh teks copywriting tag ditulis dalam Bahasa Indonesia yang profesional dan mengalir tanpa kata 'Panduan'.";
        }

        // Arahan Funneling
        $funnel_desc = match ($funnel) {
            'tofu' => 'TOFU (Top of Funnel): Berikan edukasi menyeluruh seputar tag ini, apa pentingnya, dan bagaimana mengatasi kendala umum audiens.',
            'bofu' => 'BOFU (Bottom of Funnel): Fokus langsung ke solusi nyata dari brand kami, perbandingan spesifikasi/harga, dan Call To Action kuat untuk transaksi/konsultasi.',
            default => 'MOFU (Middle of Funnel - Rekomendasi): Audiens sedang membandingkan opsi atau mencari solusi terbaik seputar tag ini. Berikan perbandingan objektif, tabel pertimbangan, kelebihan/kekurangan, dan jembatan ke solusi resmi ' . $site_name . '.',
        };

        // Integrasi Basis Data & Informasi Terkini Perusahaan
        $knowledge_data = trim($settings['knowledge_data'] ?? '');
        $knowledge_date = trim($settings['knowledge_updated_date'] ?? date_i18n('d F Y'));
        $knowledge_prompt = "";
        if (!empty($knowledge_data)) {
            $knowledge_prompt = "\nBASIS DATA & INFORMASI TERKINI PERUSAHAAN (Update: {$knowledge_date}):\n\"\"\"\n{$knowledge_data}\n\"\"\"\n(Integrasikan data harga, promo, atau info resmi perusahaan di atas secara kontekstual ke dalam copywriting tag jika relevan).\n";
        }

        // Ambil daftar artikel yang menempel pada tag ini untuk referensi konteks & anti kanibalisasi
        $tag_term = get_term_by('name', $tag_name, 'post_tag');
        $related_titles = [];
        if ($tag_term && !is_wp_error($tag_term)) {
            $tag_posts = get_posts([
                'tag_id'         => $tag_term->term_id,
                'posts_per_page' => 10,
                'post_status'    => 'publish',
                'fields'         => 'ids',
            ]);
            foreach ($tag_posts as $p_id) {
                $related_titles[] = get_the_title($p_id);
            }
        }

        // v1.6.6: kumpulkan entity/semantic keyword dari artikel yang menempel tag
        // supaya halaman hub memakai kosakata yang sama dengan cluster-nya.
        $cluster_terms = [];
        if (!empty($tag_posts)) {
            global $wpdb;
            $t_rel = APCAI_DB::table_posts_meta();
            $ids   = implode(',', array_map('intval', $tag_posts));
            $rows  = $wpdb->get_results("SELECT keywords FROM {$t_rel} WHERE post_id IN ({$ids})");
            $seen  = [];
            foreach ((array) $rows as $row) {
                $decoded = json_decode((string) ($row->keywords ?? ''), true);
                if (is_array($decoded)) {
                    foreach ($decoded as $kw) {
                        $kw = trim((string) $kw);
                        if ($kw !== '' && !isset($seen[strtolower($kw)])) {
                            $seen[strtolower($kw)] = true;
                            $cluster_terms[] = $kw;
                            if (count($cluster_terms) >= 12) break 2;
                        }
                    }
                }
            }
            // Tambah entity/semantic dari meta post (v1.6.6+).
            if (count($cluster_terms) < 12) {
                foreach ($tag_posts as $p_id) {
                    foreach (['_apcai_entity_keywords', '_apcai_semantic_keywords'] as $meta_key) {
                        $decoded = json_decode((string) get_post_meta($p_id, $meta_key, true), true);
                        if (is_array($decoded)) {
                            foreach ($decoded as $kw) {
                                $kw = trim((string) $kw);
                                if ($kw !== '' && !isset($seen[strtolower($kw)])) {
                                    $seen[strtolower($kw)] = true;
                                    $cluster_terms[] = $kw;
                                    if (count($cluster_terms) >= 12) break 3;
                                }
                            }
                        }
                    }
                }
            }
        }
        $cluster_terms_note = !empty($cluster_terms)
            ? "\nDAFTAR ENTITAS & SEMANTIC KEYWORD DARI ARTIKEL DALAM CLUSTER INI (WAJIB dipertimbangkan & disisipkan alami di konten tag):\n- " . implode("\n- ", array_slice($cluster_terms, 0, 12)) . "\n"
            : "";

        $existing_posts_note = "";
        if (!empty($related_titles)) {
            $existing_posts_note = "\nDAFTAR ARTIKEL YANG SUDAH TERBIT DI BAWAH TAG INI:\n- " . implode("\n- ", $related_titles) . "\n(Catatan: Dilarang mengulang isi artikel di atas secara verbatim! Konten tag harus menjadi direktori agregator payung tingkat tinggi / Topic Cluster).\n";
        }

        $alias_block = class_exists('APCAI_Brand')
            ? APCAI_Brand::prompt_block($site_name, strlen($tag_name) * 3 + 5)
            : '';
        $anchor_name = class_exists('APCAI_Brand')
            ? (APCAI_Brand::pick_anchor(strlen($tag_name) * 7 + 3) ?: $site_name)
            : $site_name;

        $system_prompt = "{$alias_block}Anda adalah Senior Content Strategist & Copywriter profesional untuk {$site_name}.
Tugas Anda menyusun COPYWRITING KHUSUS HALAMAN ARSIP TAG (Tag Archive Page) untuk topik: \"{$tag_name}\".
Bahasa Output: {$lang_desc}.
Target Panjang: {$word_range}.

ATURAN STRUKTUR & SEO HEADING PALING KETAT:
1. ATURAN 1 H1 (ABSOLUTE RULE):
   DILARANG KERAS menggunakan tag <h1> atau # Heading 1! Halaman arsip tag WordPress SUDAH memiliki tag <h1> bawaan dari tema untuk nama tag.
   Semua heading wajib dimulai dari:
   - ## (H2) untuk judul bagian utama (Wajib gunakan format Markdown ## Nama Judul).
   - ### (H3) untuk sub-bagian penjelasan atau poin pendukung (Wajib gunakan format Markdown ### Sub Judul).
   - #### (H4) untuk FAQ (Pertanyaan Umum) atau detail teknis (Wajib gunakan format Markdown #### FAQ).
   Dilarang keras menulis judul bagian hanya sebagai teks biasa tanpa tanda heading ## atau ###!
2. ATURAN ANTI-KANIBALISASI & DUPLICATE CONTENT (KRUSIAL):
   - Tag ini adalah HALAMAN HUB / CLUSTER AGREGATOR, BUKAN ARTIKEL TUNGGAL.
   - Jika ada postingan blog dengan judul atau kata kunci serupa, jangan menulis ulang artikel tersebut!
   - Posisi konten tag ini adalah intisari payung (overview kurasi), klasifikasi solusi, matriks evaluasi, dan pemandu navigasi pembaca menuju artikel-artikel spesifik di bawahnya.
3. FUNNEL FOCUS:
   {$funnel_desc}
4. INTEGRASI FOCUS KEYPHRASE SEO (WAJIB UNTUK SKOR HIJAU YOAST SEO):
   - Frasa kunci target adalah: \"{$tag_name}\".
   - PARAGRAF PERTAMA (INTRODUCTION): Anda WAJIB menyebutkan frasa kunci persis \"{$tag_name}\" di dalam 1-2 kalimat pertama paragraf pembuka (Keyphrase in introduction).
   - DENSITAS KATA KUNCI (KEYPHRASE DENSITY): Sebutkan frasa kunci \"{$tag_name}\" secara alami sebanyak 2 hingga 4 kali di seluruh teks agar lolos analisis densitas Yoast SEO.
   - HEADING DENGAN KATA KUNCI: Masukkan frasa \"{$tag_name}\" ke dalam minimal salah satu sub-heading ## (H2).
5. TABEL DATA / KOMPARASI:
   Wajib sertakan minimal 1 tabel data Markdown yang rapi (| Kolom 1 | Kolom 2 |) yang membandingkan opsi, estimasi biaya, atau ringkasan solusi.
6. ZERO ROBOTIC CLICHES:
   - Dilarang membuka dengan kalimat klise: 'Di era digital saat ini...', 'Dalam artikel ini...', 'Tidak dapat dipungkiri bahwa...'. Mulai langsung dengan konteks nyata audiens.
   - Dilarang membuat sub-heading klise 'Kesimpulan' atau 'Penutup'. Gunakan sub-heading aksi nyata (Langkah Praktis / Nasihat Ahli).
   - Dilarang menggunakan garis pemisah mendatar (---, ***, ___).
7. INTERNAL LINK & CALL TO ACTION:
   Sertakan link kontekstual ke Brand Resmi [{$anchor_name}]({$site_url}) dengan ajakan aksi (Call To Action) yang elegan di akhir tulisan (anchor boleh memakai alias yang diinstruksikan).
{$lang_strict_rule}

Format Output WAJIB Markdown murni dengan struktur heading ## H2, ### H3, paragraf terpisah dua baris baru, bullet points, dan tabel tanpa bungkus code block ```.";

        $user_prompt = "TAG / TOPIK: \"{$tag_name}\"\nNICHE: {$niche}\nBRAND: {$site_name}\nBRAND VOICE: {$brand_voice}\n" .
            $cluster_terms_note .
            $existing_posts_note .
            $knowledge_prompt .
            "\nTulis konten copywriting tag lengkap sekarang:";

        $model = $settings['model_writer'] ?? 'openai/gpt-4o';
        $raw = APCAI_AI_Client::chat($system_prompt, $user_prompt, $model, 0.6);

        if (is_wp_error($raw)) {
            return $raw;
        }

        // Bersihkan Markdown block wrapper jika ada
        $md = preg_replace('/^```(?:markdown|html)?\s*/i', '', trim($raw));
        $md = preg_replace('/\s*```$/', '', $md);

        // Jika AI sudah mengeluarkan HTML mentah, jangan konversi ulang agar tidak rusak
        if (preg_match('/<(?:h[2-6]|p|table|ul|ol)\b/i', $md)) {
            $html = $md;
        } else {
            // Konversi Markdown ke HTML
            $html = APCAI_Generator::markdown_to_html($md);
        }

        // Jamin 100% tidak ada tag <h1> di output
        $html = self::enforce_single_h1($html);

        return $html;
    }

    /**
     * Pastikan tidak ada tag <h1> ganda di halaman arsip
     */
    public static function enforce_single_h1(string $html): string {
        return preg_replace('/<(\/?)h1\b([^>]*)>/i', '<$1h2$2>', $html);
    }

    /**
     * Klaim render konten tag untuk satu request. Pemanggil pertama yang menang;
     * sisanya harus_RETURN description asli agar tidak dobel konten (v1.6.3).
     */
    private static function claim_content_render(): bool {
        if (self::$content_already_rendered) {
            return false;
        }
        self::$content_already_rendered = true;
        return true;
    }

    /**
     * Filter the_archive_description agar tema yang merender deskripsi tag native menampilkan konten copywriting lengkap
     */
    public static function filter_the_archive_description($description) {
        if (!is_tag() || is_admin() || !self::claim_content_render()) {
            return $description;
        }
        $term_id = get_queried_object_id();
        if (!$term_id) {
            self::$content_already_rendered = false; // beri kesempatan filter lain mencoba
            return $description;
        }
        $content = self::get_effective_tag_content($term_id);
        if (!empty($content)) {
            return self::enforce_single_h1($content);
        }
        self::$content_already_rendered = false;
        return $description;
    }

    /**
     * Filter tag_description agar tema atau plugin SEO yang memanggil tag_description() mendapatkan konten lengkap
     */
    public static function filter_tag_archive_description($description, $term_id = 0) {
        if (is_admin() || !self::claim_content_render()) {
            return $description;
        }
        if (!$term_id) {
            $term_id = get_queried_object_id();
        }
        if (!$term_id) {
            self::$content_already_rendered = false;
            return $description;
        }
        $content = self::get_effective_tag_content((int)$term_id);
        if (!empty($content)) {
            return self::enforce_single_h1($content);
        }
        self::$content_already_rendered = false;
        return $description;
    }

    /**
     * Frontend Injection: Tampilkan konten tag DI BAWAH DAFTAR POST
     */
    public static function render_tag_content_below_posts($query = null) {
        if (is_admin() || !is_tag()) {
            return;
        }

        // Pastikan hanya berjalan pada main query WordPress loop
        if (is_object($query) && method_exists($query, 'is_main_query') && !$query->is_main_query()) {
            return;
        }

        if (!self::claim_content_render()) {
            // Konten sudah ditampilkan lewat filter deskripsi arsip — jangan dobel.
            return;
        }

        $term_id = get_queried_object_id();
        if (!$term_id) {
            self::$content_already_rendered = false;
            return;
        }

        // Cek target penyimpanan: jika diset 'default' saja, jangan render di bawah postingan agar tidak ganda
        $storage = get_term_meta($term_id, '_apcai_tag_storage_target', true) ?: 'both';
        if ($storage === 'default') {
            self::$content_already_rendered = false;
            return;
        }

        $content = self::get_effective_tag_content($term_id);
        if (empty($content)) {
            self::$content_already_rendered = false;
            return;
        }

        echo "\n<!-- APCAI Tag Copywriting Hub (MOFU Below Posts) -->\n";
        echo '<section class="apcai-tag-archive-hub" style="margin-top:48px;margin-bottom:32px;padding:32px 28px;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;box-shadow:0 4px 6px -1px rgba(0,0,0,0.05);line-height:1.75;color:#1e293b;">';
        echo self::safe_tag_output($content);
        echo "</section>\n";
    }

    /**
     * Sanitasi konten tag sebelum dicetak ke frontend (v1.6.2).
     * Konten berasal dari AI/meta term — tetap treated sebagai untrusted.
     */
    private static function safe_tag_output(string $content): string {
        $allowed = [
            'p' => ['style'=>true], 'br'=>[], 'h1'=>['style'=>true], 'h2'=>['style'=>true],
            'h3'=>['style'=>true], 'h4'=>['style'=>true], 'h5'=>[], 'h6'=>[],
            'strong'=>[], 'b'=>[], 'em'=>[], 'i'=>[], 'u'=>[], 's'=>[], 'mark'=>[],
            'ul'=>['style'=>true], 'ol'=>['style'=>true], 'li'=>[],
            'blockquote'=>['style'=>true], 'pre'=>[], 'code'=>['class'=>true],
            'a' => ['href'=>true, 'title'=>true, 'target'=>true, 'rel'=>true, 'style'=>true],
            'img' => ['src'=>true, 'alt'=>true, 'title'=>true, 'loading'=>true, 'style'=>true],
            'table'=>['style'=>true], 'thead'=>[], 'tbody'=>[], 'tr'=>[],
            'th'=>['style'=>true], 'td'=>['style'=>true],
            'div'=>['class'=>true, 'style'=>true], 'section'=>['class'=>true, 'style'=>true],
            'span'=>['style'=>true], 'hr'=>[],
        ];
        return wp_kses(self::enforce_single_h1($content), $allowed);
    }

    /**
     * Shortcode [apcai_tag_content] untuk Page Builder / Tema Modern
     */
    public static function shortcode_tag_content($atts) {
        if (!is_tag()) {
            return '';
        }
        $term_id = get_queried_object_id();
        if (!$term_id) {
            return '';
        }
        $content = self::get_effective_tag_content($term_id);
        if (empty($content)) {
            return '';
        }
        return '<div class="apcai-tag-archive-hub" style="margin-top:32px;padding:28px 24px;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;line-height:1.75;">' . self::safe_tag_output($content) . '</div>';
    }

    /**
     * AJAX: Generate Copywriting Tag Individual
     */
    public static function ajax_generate_tag_copywriting() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $tag_name = sanitize_text_field(wp_unslash($_POST['tag_name'] ?? ''));
        $tag_id   = absint($_POST['tag_id'] ?? 0);
        $lang     = sanitize_text_field(wp_unslash($_POST['lang'] ?? 'id'));
        $length   = sanitize_text_field(wp_unslash($_POST['length'] ?? 'medium'));
        $funnel   = sanitize_text_field(wp_unslash($_POST['funnel'] ?? 'mofu'));
        $storage  = sanitize_text_field(wp_unslash($_POST['storage_target'] ?? 'both'));

        if (empty($tag_name) && $tag_id > 0) {
            $term = get_term($tag_id, 'post_tag');
            if ($term && !is_wp_error($term)) {
                $tag_name = $term->name;
            }
        }

        if (empty($tag_name)) {
            wp_send_json_error('Nama tag tidak boleh kosong.');
        }

        if ($tag_id > 0 && self::tag_is_cooling_down($tag_id)) {
            self::log_copywriting('skipped', "Tag dilewati (circuit breaker): <strong>{$tag_name}</strong> gagal " . self::TAG_FAIL_LIMIT . "x berturut. Perbaiki AI/model lalu tunggu 24 jam atau reset via Edit Tag.", [
                'reason' => 'circuit_breaker',
                'tag_id' => $tag_id,
            ]);
            wp_send_json_error('Tag sedang dalam cooldown setelah 3 kegagalan berturut. Perbaiki koneksi AI/model terlebih dahulu.');
        }

        $res = self::generate_tag_copywriting($tag_name, $lang, $length, $funnel);
        if (is_wp_error($res)) {
            $state = $tag_id > 0 ? self::tag_record_failure($tag_id) : null;
            self::log_copywriting('failed', "Gagal generate copywriting Tag: <strong>{$tag_name}</strong> — " . $res->get_error_message() . self::tag_log_links($tag_id, $tag_name), [
                'error_code'  => $res->get_error_code(),
                'attempt'     => $state['count'] ?? 0,
                'tag_id'      => $tag_id,
                'next_retry_at' => ($state && $state['count'] >= self::TAG_FAIL_LIMIT) ? gmdate('Y-m-d H:i:s', $state['last_at'] + self::TAG_FAIL_TTL) : '',
            ]);
            wp_send_json_error($res->get_error_message());
        }

        if ($tag_id > 0) {
            self::tag_clear_failure($tag_id);
            update_term_meta($tag_id, '_apcai_tag_storage_target', $storage);
            update_term_meta($tag_id, '_apcai_tag_lang', $lang);
            update_term_meta($tag_id, '_apcai_tag_length', $length);
            update_term_meta($tag_id, '_apcai_tag_funnel', $funnel);

            if ($storage === 'hub' || $storage === 'both') {
                update_term_meta($tag_id, '_apcai_tag_copywriting', $res);
            } else {
                delete_term_meta($tag_id, '_apcai_tag_copywriting');
            }

            if ($storage === 'default' || $storage === 'both') {
                self::update_term_description_safely($tag_id, $res);
            }

            // Auto input frasa kunci utama Yoast & Rank Math dengan resolusi anti-kanibalisasi
            $safe_tag_kw = APCAI_SEO_Helper::resolve_cannibalization($tag_name, 'tag', $tag_id, $lang);
            APCAI_SEO_Helper::set_term_focus_keyword($tag_id, $safe_tag_kw, 'post_tag');
        }

        self::log_copywriting('success', "Generated copywriting for Tag: <strong>{$tag_name}</strong> (" . str_word_count(strip_tags($res)) . " words | Lang: " . strtoupper($lang) . " | Funnel: " . strtoupper($funnel) . " | Target: " . strtoupper($storage) . ")" . self::tag_log_links($tag_id, $tag_name), [
            'tag_id'   => $tag_id,
            'lang'     => $lang,
            'funnel'   => $funnel,
            'storage'  => $storage,
        ]);

        wp_send_json_success([
            'content'        => $res,
            'word_count'     => str_word_count(strip_tags($res)),
            'storage_target' => $storage,
            'message'        => 'Copywriting tag berhasil di-generate dan disimpan!',
        ]);
    }

    /**
     * AJAX: Ambil seluruh daftar tag kosong untuk batch runner
     */
    public static function ajax_get_empty_tags() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $empty = self::get_empty_tags();
        wp_send_json_success([
            'tags'  => $empty,
            'total' => count($empty),
        ]);
    }

    /**
     * AJAX: Proses 1 tag dalam batch queue
     */
    public static function ajax_batch_generate_single_tag() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $tag_id   = absint($_POST['tag_id'] ?? 0);
        $tag_name = sanitize_text_field(wp_unslash($_POST['tag_name'] ?? ''));
        $lang     = sanitize_text_field(wp_unslash($_POST['lang'] ?? 'id'));
        $length   = sanitize_text_field(wp_unslash($_POST['length'] ?? 'medium'));
        $funnel   = sanitize_text_field(wp_unslash($_POST['funnel'] ?? 'mofu'));
        $storage  = sanitize_text_field(wp_unslash($_POST['storage_target'] ?? 'both'));

        if ($tag_id <= 0 && !empty($tag_name)) {
            $t = get_term_by('name', $tag_name, 'post_tag');
            if ($t) $tag_id = $t->term_id;
        }

        if (empty($tag_name) && $tag_id > 0) {
            $t = get_term($tag_id, 'post_tag');
            if ($t && !is_wp_error($t)) $tag_name = $t->name;
        }

        if (empty($tag_name) || $tag_id <= 0) {
            wp_send_json_error('Tag tidak valid.');
        }

        if (self::tag_is_cooling_down($tag_id)) {
            self::log_copywriting('skipped', "Tag dilewati (circuit breaker): <strong>{$tag_name}</strong> gagal " . self::TAG_FAIL_LIMIT . "x berturut.", [
                'reason' => 'circuit_breaker',
                'tag_id' => $tag_id,
            ]);
            wp_send_json_error('Tag sedang dalam cooldown setelah 3 kegagalan berturut.');
        }

        $res = self::generate_tag_copywriting($tag_name, $lang, $length, $funnel);
        if (is_wp_error($res)) {
            $state = self::tag_record_failure($tag_id);
            self::log_copywriting('failed', "Gagal generate copywriting Tag: <strong>{$tag_name}</strong> — " . $res->get_error_message() . self::tag_log_links($tag_id, $tag_name), [
                'error_code'  => $res->get_error_code(),
                'attempt'     => $state['count'],
                'tag_id'      => $tag_id,
                'next_retry_at' => $state['count'] >= self::TAG_FAIL_LIMIT ? gmdate('Y-m-d H:i:s', $state['last_at'] + self::TAG_FAIL_TTL) : '',
            ]);
            wp_send_json_error($res->get_error_message());
        }

        self::tag_clear_failure($tag_id);
        update_term_meta($tag_id, '_apcai_tag_storage_target', $storage);
        update_term_meta($tag_id, '_apcai_tag_lang', $lang);
        update_term_meta($tag_id, '_apcai_tag_length', $length);
        update_term_meta($tag_id, '_apcai_tag_funnel', $funnel);

        if ($storage === 'hub' || $storage === 'both') {
            update_term_meta($tag_id, '_apcai_tag_copywriting', $res);
        } else {
            delete_term_meta($tag_id, '_apcai_tag_copywriting');
        }

        if ($storage === 'default' || $storage === 'both') {
            self::update_term_description_safely($tag_id, $res);
        }

        // Auto input ke frasa kunci Yoast SEO & Rank Math dengan resolusi anti-kanibalisasi
        $safe_tag_kw = APCAI_SEO_Helper::resolve_cannibalization($tag_name, 'tag', $tag_id, $lang);
        APCAI_SEO_Helper::set_term_focus_keyword($tag_id, $safe_tag_kw, 'post_tag');

        // Catat ke Log dengan Link URL yang bisa diklik
        $word_count = str_word_count(strip_tags($res));
        self::log_copywriting('success', "Generated copywriting for Tag: <strong>{$tag_name}</strong> ({$word_count} words | Lang: " . strtoupper($lang) . " | Funnel: " . strtoupper($funnel) . " | Target: " . strtoupper($storage) . ")" . self::tag_log_links($tag_id, $tag_name), [
            'tag_id'   => $tag_id,
            'lang'     => $lang,
            'funnel'   => $funnel,
            'storage'  => $storage,
        ]);

        wp_send_json_success([
            'tag_id'         => $tag_id,
            'tag_name'       => $tag_name,
            'word_count'     => str_word_count(strip_tags($res)),
            'lang'           => strtoupper($lang),
            'funnel'         => strtoupper($funnel),
            'storage_target' => $storage,
        ]);
    }

    /**
     * AJAX: Toggle background auto-schedule untuk tag
     */
    public static function ajax_toggle_tag_schedule() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $enabled = !empty($_POST['enabled']) ? 1 : 0;
        $settings = get_option('apcai_settings', []);
        $settings['tag_schedule_enabled'] = $enabled;
        if (isset($_POST['lang'])) $settings['tag_default_lang'] = sanitize_text_field($_POST['lang']);
        if (isset($_POST['length'])) $settings['tag_default_length'] = sanitize_text_field($_POST['length']);
        if (isset($_POST['funnel'])) $settings['tag_default_funnel'] = sanitize_text_field($_POST['funnel']);
        if (isset($_POST['storage_target'])) $settings['tag_default_storage_target'] = sanitize_text_field($_POST['storage_target']);
        if (isset($_POST['daily_count'])) $settings['tag_schedule_daily_count'] = max(1, min(20, (int)$_POST['daily_count']));
        if (isset($_POST['exec_mode'])) $settings['tag_schedule_execution_mode'] = sanitize_text_field($_POST['exec_mode']);
        update_option('apcai_settings', $settings);
        self::sync_tag_schedule();

        wp_send_json_success([
            'enabled' => $enabled,
            'message' => $enabled ? 'Pengaturan Auto-Schedule Tag berhasil disimpan!' : 'Auto-Schedule Tag dinonaktifkan.',
        ]);
    }

    /**
     * AJAX: Simpan Manual Copywriting Tag
     */
    public static function ajax_save_tag_copywriting() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $tag_id  = absint($_POST['tag_id'] ?? 0);
        $content = self::enforce_single_h1(wp_unslash($_POST['content'] ?? ''));
        $lang    = sanitize_text_field(wp_unslash($_POST['lang'] ?? 'id'));
        $length  = sanitize_text_field(wp_unslash($_POST['length'] ?? 'medium'));
        $funnel  = sanitize_text_field(wp_unslash($_POST['funnel'] ?? 'mofu'));
        $storage = sanitize_text_field(wp_unslash($_POST['storage_target'] ?? 'both'));

        if ($tag_id <= 0) {
            wp_send_json_error('ID tag tidak valid.');
        }

        update_term_meta($tag_id, '_apcai_tag_storage_target', $storage);
        update_term_meta($tag_id, '_apcai_tag_lang', $lang);
        update_term_meta($tag_id, '_apcai_tag_length', $length);
        update_term_meta($tag_id, '_apcai_tag_funnel', $funnel);

        if ($storage === 'hub' || $storage === 'both') {
            update_term_meta($tag_id, '_apcai_tag_copywriting', $content);
        } else {
            delete_term_meta($tag_id, '_apcai_tag_copywriting');
        }

        if ($storage === 'default' || $storage === 'both') {
            self::update_term_description_safely($tag_id, $content);
        }

        $term = get_term($tag_id, 'post_tag');
        if ($term && !is_wp_error($term)) {
            $safe_tag_kw = APCAI_SEO_Helper::resolve_cannibalization($term->name, 'tag', $tag_id, $lang);
            APCAI_SEO_Helper::set_term_focus_keyword($tag_id, $safe_tag_kw, 'post_tag');
        }

        wp_send_json_success('Konten tag berhasil diperbarui.');
    }

    /**
     * Langkah Cron Background: Otomatis mengisi tag kosong sesuai kuota harian
     */
    public static function cron_step_tag_generator(): bool {
        $settings = get_option('apcai_settings', []);
        if (empty($settings['tag_schedule_enabled'])) {
            return false;
        }

        // Cek kuota harian tag yang sudah dibuat hari ini
        $today = date_i18n('Y-m-d');
        $tracker = get_option('apcai_tag_daily_tracker', ['date' => $today, 'count' => 0]);
        if ($tracker['date'] !== $today) {
            $tracker = ['date' => $today, 'count' => 0];
        }

        $daily_limit = max(1, min(20, (int)($settings['tag_schedule_daily_count'] ?? 3)));
        if ($tracker['count'] >= $daily_limit) {
            return false; // Kuota hari ini sudah terpenuhi secara organik
        }

        $empty_tags = self::get_empty_tags();
        if (empty($empty_tags)) {
            return false;
        }

        // Ambil 1 tag kosong teratas
        $target  = $empty_tags[0];
        $lang    = $settings['tag_default_lang'] ?? 'id';
        $length  = $settings['tag_default_length'] ?? 'medium';
        $funnel  = $settings['tag_default_funnel'] ?? 'mofu';
        $storage = $settings['tag_default_storage_target'] ?? 'both';

        if (self::tag_is_cooling_down($target['id'])) {
            self::log_copywriting('skipped', "Auto-Scheduled Tag dilewati (circuit breaker): <strong>{$target['name']}</strong> gagal " . self::TAG_FAIL_LIMIT . "x berturut.", [
                'reason' => 'circuit_breaker',
                'tag_id' => $target['id'],
            ]);
            return false;
        }

        $res = self::generate_tag_copywriting($target['name'], $lang, $length, $funnel);
        if (is_wp_error($res)) {
            $state = self::tag_record_failure($target['id']);
            self::log_copywriting('failed', "Gagal auto-generate Tag: <strong>{$target['name']}</strong> — " . $res->get_error_message() . self::tag_log_links($target['id'], $target['name']), [
                'error_code'  => $res->get_error_code(),
                'attempt'     => $state['count'],
                'tag_id'      => $target['id'],
                'next_retry_at' => $state['count'] >= self::TAG_FAIL_LIMIT ? gmdate('Y-m-d H:i:s', $state['last_at'] + self::TAG_FAIL_TTL) : '',
            ]);
            return false;
        }

        self::tag_clear_failure($target['id']);
        update_term_meta($target['id'], '_apcai_tag_storage_target', $storage);
        update_term_meta($target['id'], '_apcai_tag_lang', $lang);
        update_term_meta($target['id'], '_apcai_tag_length', $length);
        update_term_meta($target['id'], '_apcai_tag_funnel', $funnel);

        if ($storage === 'hub' || $storage === 'both') {
            update_term_meta($target['id'], '_apcai_tag_copywriting', $res);
        } else {
            delete_term_meta($target['id'], '_apcai_tag_copywriting');
        }

        if ($storage === 'default' || $storage === 'both') {
            self::update_term_description_safely($target['id'], $res);
        }

        // Auto input ke frasa kunci Yoast SEO & Rank Math dengan resolusi anti-kanibalisasi
        $safe_target_kw = APCAI_SEO_Helper::resolve_cannibalization($target['name'], 'tag', $target['id'], $lang);
        APCAI_SEO_Helper::set_term_focus_keyword($target['id'], $safe_target_kw, 'post_tag');

        // Update kuota tracker hari ini
        $tracker['count']++;
        update_option('apcai_tag_daily_tracker', $tracker);

        // Catat ke Log dengan Link URL yang bisa diklik
        $word_count = str_word_count(strip_tags($res));
        self::log_copywriting('success', "Auto-Scheduled Tag copywriting generated: <strong>{$target['name']}</strong> ({$tracker['count']}/{$daily_limit} today | {$word_count} words | Lang: " . strtoupper($lang) . " | Funnel: " . strtoupper($funnel) . " | Target: " . strtoupper($storage) . ")" . self::tag_log_links($target['id'], $target['name']), [
            'tag_id'   => $target['id'],
            'lang'     => $lang,
            'funnel'   => $funnel,
            'storage'  => $storage,
        ]);

        return true;
    }

    /**
     * Sinkronisasi Jadwal Cron Khusus Tag (Independen dari Jadwal Artikel)
     */
    public static function sync_tag_schedule() {
        $settings = get_option('apcai_settings', []);
        $enabled = !empty($settings['tag_schedule_enabled']);

        if (!$enabled) {
            update_option('apcai_tag_scheduled_slots_today', []);
            if (wp_next_scheduled('apcai_cron_tag_executor')) {
                wp_clear_scheduled_hook('apcai_cron_tag_executor');
            }
            return;
        }

        // Pastikan cron hook terdaftar setiap 10 menit
        if (!wp_next_scheduled('apcai_cron_tag_executor')) {
            wp_schedule_event(time() + 60, 'apcai_ten_minutes', 'apcai_cron_tag_executor');
        }

        $daily_count = max(1, min(20, (int)($settings['tag_schedule_daily_count'] ?? 3)));
        $now = current_time('timestamp');
        $today_start = strtotime('today midnight', $now);

        // Rentang jam aktif pengerjaan tag (08:00 - 21:00)
        $start_hour = 8;
        $end_hour = 21;
        $total_minutes = ($end_hour - $start_hour) * 60;
        $step = floor($total_minutes / $daily_count);

        $timestamps = [];
        for ($i = 0; $i < $daily_count; $i++) {
            $base_offset = $i * $step;
            $jitter = rand(0, max(5, $step - 10));
            $minute_offset = $base_offset + $jitter;
            $slot_ts = $today_start + ($start_hour * 3600) + ($minute_offset * 60);

            if ($slot_ts > $now) {
                $timestamps[] = $slot_ts;
            }
        }
        sort($timestamps);

        update_option('apcai_tag_scheduled_slots_today', $timestamps);
        update_option('apcai_tag_slots_generated_date', date_i18n('Y-m-d', $now));
    }

    /**
     * Eksekutor Cron Terjadwal Khusus Tag (HANYA MEMBUAT TAG, TIDAK MEMPOSTING ARTIKEL)
     */
    public static function run_scheduled_tag_posting() {
        $settings = get_option('apcai_settings', []);
        if (empty($settings['tag_schedule_enabled'])) {
            return;
        }

        $now = current_time('timestamp');
        $today_date = date_i18n('Y-m-d', $now);
        $last_generated_date = get_option('apcai_tag_slots_generated_date', '');
        $slots = get_option('apcai_tag_scheduled_slots_today', []);

        // Sinkronisasi ulang jika berganti hari atau slot kosong
        if ($last_generated_date !== $today_date || empty($slots) || !is_array($slots)) {
            self::sync_tag_schedule();
            $slots = get_option('apcai_tag_scheduled_slots_today', []);
        }

        $due_slots = [];
        $remaining_slots = [];

        foreach ($slots as $ts) {
            if ($ts <= $now) {
                $due_slots[] = $ts;
            } else {
                $remaining_slots[] = $ts;
            }
        }

        if (empty($due_slots)) {
            // v1.6.1: dulu diam tanpa log kalau sync menghasilkan 0 slot (semua jam terlewat
            // saat pergantian hari/bulan). Catat sekali per hari agar kasus ini terlihat.
            $notice_key = 'apcai_empty_tag_slots_notice_' . $today_date;
            if (!get_transient($notice_key)) {
                self::log_copywriting('skipped', 'Tidak ada slot tag tersisa hari ini (jam aktif sudah terlewat). Jadwal dibuat ulang otomatis besok pagi.', [
                    'reason' => 'empty_slots_after_sync',
                    'date'   => $today_date,
                ]);
                set_transient($notice_key, 1, 12 * HOUR_IN_SECONDS);
            }
            return;
        }

        update_option('apcai_tag_scheduled_slots_today', $remaining_slots);

        // Eksekusi tepat 1 copywriting tag
        self::cron_step_tag_generator();
    }

    /**
     * Frontend 301 Redirect untuk Tag yang telah dihapus
     */
    public static function handle_deleted_tag_redirect() {
        if (!is_404() && !is_tag()) {
            return;
        }

        $req_uri = $_SERVER['REQUEST_URI'] ?? '';
        if (empty($req_uri)) {
            return;
        }

        // Ambil daftar slug/path tag yang pernah dihapus
        $deleted_redirects = get_option('apcai_deleted_tag_redirects', []);
        if (empty($deleted_redirects) || !is_array($deleted_redirects)) {
            // Jika 404 pada URL berpola /tag/, redirect juga ke home agar bersih
            if (is_404() && preg_match('#/tag/([^/?]+)#i', $req_uri)) {
                wp_safe_redirect(home_url('/'), 301);
                exit;
            }
            return;
        }

        $clean_uri = trim(parse_url($req_uri, PHP_URL_PATH), '/');
        foreach ($deleted_redirects as $slug => $target) {
            if (str_contains($clean_uri, $slug)) {
                wp_safe_redirect(home_url('/'), 301);
                exit;
            }
        }

        if (is_404() && preg_match('#/tag/([^/?]+)#i', $req_uri)) {
            wp_safe_redirect(home_url('/'), 301);
            exit;
        }
    }

    /**
     * AJAX: Memuat data tag dengan Pagination & Pencarian (Solusi 1000+ tag)
     */
    public static function ajax_load_tags_paged() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $page     = max(1, absint($_POST['page'] ?? 1));
        $per_page = max(10, min(200, absint($_POST['per_page'] ?? 50)));
        $search   = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
        $filter   = sanitize_text_field(wp_unslash($_POST['filter'] ?? 'all'));
        $offset   = ($page - 1) * $per_page;

        $args = [
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
            'number'     => $per_page,
            'offset'     => $offset,
            'orderby'    => 'count',
            'order'      => 'DESC',
        ];

        if (!empty($search)) {
            $args['search'] = $search;
        }

        $terms = get_terms($args);
        $total_terms = wp_count_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
            'search'     => !empty($search) ? $search : '',
        ]);
        if (is_wp_error($total_terms)) {
            $total_terms = 0;
        }

        $items = [];
        if (!empty($terms) && !is_wp_error($terms)) {
            foreach ($terms as $t) {
                $content = self::get_effective_tag_content($t->term_id);
                $words = !empty($content) ? str_word_count(strip_tags($content)) : 0;
                $has_content = ($words >= self::MIN_CONTENT_WORDS);
                $t_lang = strtoupper(get_term_meta($t->term_id, '_apcai_tag_lang', true) ?: 'ID');
                $t_funnel = strtoupper(get_term_meta($t->term_id, '_apcai_tag_funnel', true) ?: 'MOFU');
                $yoast_kw = (class_exists('APCAI_SEO_Helper') ? APCAI_SEO_Helper::get_term_focus_keyword($t->term_id, 'post_tag') : '') ?: $t->name;
                $tag_link = get_term_link($t);

                if ($filter === 'empty' && $has_content) continue;
                if ($filter === 'filled' && !$has_content) continue;

                $items[] = [
                    'id'          => $t->term_id,
                    'name'        => $t->name,
                    'slug'        => $t->slug,
                    'count'       => $t->count,
                    'has_content' => $has_content,
                    'words'       => $words,
                    'lang'        => $t_lang,
                    'funnel'      => $t_funnel,
                    'yoast_kw'    => $yoast_kw,
                    'edit_url'    => get_edit_term_link($t->term_id, 'post_tag'),
                    'view_url'    => (!is_wp_error($tag_link)) ? $tag_link : '',
                ];
            }
        }

        wp_send_json_success([
            'items'        => $items,
            'total'        => (int)$total_terms,
            'page'         => $page,
            'per_page'     => $per_page,
            'total_pages'  => ceil($total_terms / $per_page),
        ]);
    }

    /**
     * AJAX: Analisa Tag oleh AI & Rules SEO (Deteksi Kandidat Hapus)
     */
    public static function ajax_analyze_tags_with_ai() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $settings = get_option('apcai_settings', []);
        $site_name   = $settings['site_name'] ?? get_bloginfo('name');
        $niche       = $settings['niche'] ?? '';
        $audience    = $settings['audience'] ?? '';
        $brand_voice = $settings['brand_voice'] ?? '';
        $knowledge   = $settings['knowledge_data'] ?? '';

        // Ambil batch tag (maksimal 150 tag per klik audit untuk ketepatan token & respon cepat)
        $offset = absint($_POST['offset'] ?? 0);
        $limit  = 120;

        // Opsi Filter Kriteria Audit dari UI
        $filter_zombie    = !empty($_POST['crit_zombie']);
        $filter_longtail  = !empty($_POST['crit_longtail']);
        $filter_garbage   = !empty($_POST['crit_garbage']);
        $filter_niche     = !empty($_POST['crit_niche']);
        $protect_copy     = !empty($_POST['protect_copy']); // Proteksi tag yang sudah ada copywriting AI
        $max_words_thresh = max(2, min(10, absint($_POST['max_words'] ?? 3)));

        $terms = get_terms([
            'taxonomy'   => 'post_tag',
            'hide_empty' => false,
            'number'     => $limit,
            'offset'     => $offset,
            'orderby'    => 'id',
            'order'      => 'ASC',
        ]);

        $total_all_tags = wp_count_terms(['taxonomy' => 'post_tag', 'hide_empty' => false]);
        if (is_wp_error($total_all_tags)) {
            $total_all_tags = 0;
        }

        if (empty($terms) || is_wp_error($terms)) {
            wp_send_json_success([
                'candidates' => [],
                'scanned'    => 0,
                'offset'     => $offset,
                'total_all'  => (int)$total_all_tags,
                'is_done'    => true,
            ]);
        }

        $candidates = [];
        $unclear_for_ai = [];

        // Tahap 1: Evaluasi Deterministic Rules SEO
        foreach ($terms as $t) {
            $has_copywriting = !empty(trim((string)get_term_meta($t->term_id, '_apcai_tag_copywriting', true)));

            // Proteksi Mutlak: Jangan sentuh tag yang sudah dibuatkan copywriting jika proteksi aktif
            if ($protect_copy && $has_copywriting) {
                continue;
            }

            $words = array_values(array_filter(explode(' ', trim($t->name))));
            $word_count = count($words);

            // Kriteria 1: Zombie Tag (0 Post)
            if ($filter_zombie && $t->count == 0) {
                $candidates[] = [
                    'id'          => $t->term_id,
                    'name'        => $t->name,
                    'slug'        => $t->slug,
                    'count'       => $t->count,
                    'has_copy'    => $has_copywriting,
                    'word_count'  => $word_count,
                    'reason_type' => 'zombie',
                    'reason_text' => 'Zombie Tag (0 Post) - Halaman kosong thin-content berisiko de-index.',
                    'action'      => 'delete',
                ];
                continue;
            }

            // Kriteria 2: Terlalu Panjang / Long-Tail Sentence (> max_words_thresh)
            if ($filter_longtail && $word_count > $max_words_thresh) {
                $candidates[] = [
                    'id'          => $t->term_id,
                    'name'        => $t->name,
                    'slug'        => $t->slug,
                    'count'       => $t->count,
                    'has_copy'    => $has_copywriting,
                    'word_count'  => $word_count,
                    'reason_type' => 'longtail',
                    'reason_text' => "Long-Tail Spam ({$word_count} kata > {$max_words_thresh} kata) - Format kalimat panjang harusnya jadi judul artikel, bukan tag.",
                    'action'      => 'delete',
                ];
                continue;
            }

            // Kriteria 3: Karakter Spam / Rusak / Angka Acak
            if ($filter_garbage && (preg_match('/[<>{}\[\]\^\*\$#@!~%]/', $t->name) || is_numeric($t->name))) {
                $candidates[] = [
                    'id'          => $t->term_id,
                    'name'        => $t->name,
                    'slug'        => $t->slug,
                    'count'       => $t->count,
                    'has_copy'    => $has_copywriting,
                    'word_count'  => $word_count,
                    'reason_type' => 'garbage',
                    'reason_text' => 'Karakter Rusak / Simbol Acak - Terindikasi tag spam / error scraping.',
                    'action'      => 'delete',
                ];
                continue;
            }

            // Tag pendek yang lolos rules awal dikumpulkan untuk dicek relevansi topiknya oleh AI (hanya jika opsi relevansi aktif)
            if ($filter_niche) {
                $unclear_for_ai[] = [
                    'id'       => $t->term_id,
                    'name'     => $t->name,
                    'slug'     => $t->slug,
                    'count'    => $t->count,
                    'has_copy' => $has_copywriting,
                ];
            }
        }

        // Tahap 2: AI Evaluation untuk Relevansi Niche & Topical Authority
        if (!empty($unclear_for_ai)) {
            $tag_sample_list = [];
            foreach ($unclear_for_ai as $item) {
                $tag_sample_list[] = "ID:{$item['id']}|Name:{$item['name']}|Posts:{$item['count']}";
            }

            $ai_prompt_system = "Anda adalah Lead SEO Auditor & Topical Authority Architect profesional.
Tugas Anda mengevaluasi daftar tag WordPress berdasarkan profil identitas website:
- Nama Situs: {$site_name}
- Niche Utama: {$niche}
- Target Audiens: {$audience}
- Brand Voice: {$brand_voice}
- Basis Pengetahuan Bisnis: " . substr($knowledge, 0, 1000) . "

KRITERIA KANDIDAT HAPUS:
1. Tidak relevan sama sekali dengan Niche & Profil Bisnis di atas (Out of Niche).
2. Tag dengan 1 post yang topiknya terlalu sempit / tidak layak jadi payung kategori topik.
3. Istilah asing/melenceng yang membingungkan relevansi Google terhadap website ini.

Balas HANYA dalam format JSON array yang memuat tag yang TIDAK LAYAK disimpan (kandidat hapus). Struktur:
[
  {
    \"id\": 123,
    \"reason\": \"Out of Niche / Mismatch topik bisnis...\"
  }
]
Jika semua tag di daftar layak dipertahankan, balas dengan array kosong: []";

            $ai_prompt_user = "Berikut daftar tag yang perlu Anda evaluasi:\n" . implode("\n", $tag_sample_list);

            $model = $settings['model_planner'] ?? 'gemini-2.5-flash';
            $ai_res = APCAI_AI_Client::chat($ai_prompt_system, $ai_prompt_user, $model, 0.2, 'planner');

            if (!is_wp_error($ai_res)) {
                $clean_json = preg_replace('/```json\s*|\s*```/', '', trim($ai_res));
                $parsed = json_decode($clean_json, true);
                if (is_array($parsed)) {
                    $ai_bad_map = [];
                    foreach ($parsed as $p) {
                        if (!empty($p['id'])) {
                            $ai_bad_map[$p['id']] = $p['reason'] ?? 'Tidak relevan dengan profil niche website.';
                        }
                    }

                    foreach ($unclear_for_ai as $u) {
                        if (isset($ai_bad_map[$u['id']])) {
                            $candidates[] = [
                                'id'          => $u['id'],
                                'name'        => $u['name'],
                                'slug'        => $u['slug'],
                                'count'       => $u['count'],
                                'has_copy'    => $u['has_copy'] ?? false,
                                'word_count'  => count(explode(' ', $u['name'])),
                                'reason_type' => 'out_of_niche',
                                'reason_text' => 'AI Review: ' . $ai_bad_map[$u['id']],
                                'action'      => 'delete',
                            ];
                        }
                    }
                }
            }
        }

        $scanned_count = count($terms);
        $next_offset   = $offset + $scanned_count;
        $is_done       = ($next_offset >= $total_all_tags) || ($scanned_count < $limit);

        wp_send_json_success([
            'candidates' => $candidates,
            'scanned'    => $scanned_count,
            'offset'     => $next_offset,
            'total_all'  => (int)$total_all_tags,
            'is_done'    => $is_done,
        ]);
    }

    /**
     * AJAX: Hapus Massal Tag Terpilih + Buat Redirect 301 ke Home
     */
    public static function ajax_bulk_delete_tags() {
        check_ajax_referer('apcai_tag_nonce', 'nonce');
        if (!current_user_can('manage_categories')) {
            wp_send_json_error('Unauthorized');
        }

        $tag_ids = array_map('absint', (array)($_POST['tag_ids'] ?? []));
        $tag_ids = array_filter($tag_ids);

        if (empty($tag_ids)) {
            wp_send_json_error('Tidak ada tag yang dipilih.');
        }

        $deleted_redirects = get_option('apcai_deleted_tag_redirects', []);
        if (!is_array($deleted_redirects)) {
            $deleted_redirects = [];
        }

        $deleted_count = 0;
        $deleted_names = [];

        foreach ($tag_ids as $id) {
            $term = get_term($id, 'post_tag');
            if ($term && !is_wp_error($term)) {
                $slug = $term->slug;
                $name = $term->name;

                // Catat ke daftar redirect 301 ke Home
                $deleted_redirects[$slug] = home_url('/');

                // Hapus term secara permanen di database WordPress
                $res = wp_delete_term($id, 'post_tag');
                if ($res && !is_wp_error($res)) {
                    $deleted_count++;
                    $deleted_names[] = $name;
                }
            }
        }

        // Simpan database redirect
        update_option('apcai_deleted_tag_redirects', $deleted_redirects);

        // Catat ke Log Aktivitas
        if ($deleted_count > 0) {
            global $wpdb;
            $table_logs = APCAI_DB::table_logs();
            $wpdb->insert($table_logs, [
                'action_type' => 'tag_cleanup',
                'status'      => 'success',
                'message'     => "AI Tag Cleaner: Dihapus {$deleted_count} tag tidak sehat/spam & otomatis di-redirect 301 ke Home. Tag contoh: " . implode(', ', array_slice($deleted_names, 0, 5)),
                'created_at'  => current_time('mysql'),
            ]);
        }

        wp_send_json_success([
            'deleted_count' => $deleted_count,
            'message'       => "Berhasil menghapus {$deleted_count} tag! Semua link bekas tag otomatis di-redirect 301 ke Homepage demi keamanan SEO.",
        ]);
    }
}
