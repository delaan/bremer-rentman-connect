<?php
/**
 * Plugin Name: Bremer Rentman Connect
 * Description: Verhuurcatalogus, beschikbaarheid en huuraanvragen voor WooCommerce.
 * Version: 1.3.0
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Requires Plugins: woocommerce
 * Author: Bremer Media & Events
 * Update URI: https://github.com/#bremer-rentman
 */
namespace BremerRM;
defined("ABSPATH") || exit();
require __DIR__ . "/selection.php";
require __DIR__ . "/sync.php";
require __DIR__ . "/dashboard.php";
require __DIR__ . "/shop.php";
require __DIR__ . "/updates.php";
function cfg($key)
{
    return get_option("brm_config", [])[$key] ?? "";
}
function token()
{
    if (defined("BREMER_RENTMAN_TOKEN")) {
        return BREMER_RENTMAN_TOKEN;
    }
    $v = base64_decode(get_option("brm_key", ""), true);
    return $v &&
        strlen($v) > 40 &&
        function_exists("sodium_crypto_secretbox_open")
        ? (sodium_crypto_secretbox_open(
            substr($v, 24),
            substr($v, 0, 24),
            hash("sha256", wp_salt("auth"), true),
        ) ?:
            "")
        : "";
}
function logline($msg)
{
    $l = get_option("brm_log", []);
    array_unshift($l, wp_date("d-m H:i") . " · " . $msg);
    update_option("brm_log", array_slice($l, 0, 60), false);
}
function api($path, $body = null)
{
    if (!token()) {
        throw new \Exception("Vul de API-sleutel opnieuw in.");
    }
    $url = str_starts_with($path, "/")
        ? "https://api.rentman.net" . $path
        : $path;
    if (
        !preg_match(
            '~^https://api\.rentman\.net/[a-zA-Z0-9/:_?&%.=+,-]+$~D',
            $url,
        )
    ) {
        throw new \Exception("Ongeldig API-pad.");
    }
    $args = [
        "timeout" => 15,
        "redirection" => 0,
        "headers" => [
            "Authorization" => "Bearer " . token(),
            "Content-Type" => "application/json",
        ],
    ];
    if ($body !== null) {
        $args["method"] = "POST";
        $args["body"] = wp_json_encode($body);
    }
    static $last = 0;
    $pause = 0.12 - (microtime(true) - $last);
    if ($pause > 0) {
        usleep((int) ($pause * 1000000));
    }
    $last = microtime(true);
    $r = wp_remote_request($url, $args);
    if (is_wp_error($r)) {
        throw new \Exception("Verbinding mislukt of verlopen.");
    }
    $code = wp_remote_retrieve_response_code($r);
    $data = json_decode(wp_remote_retrieve_body($r), true);
    if ($code < 200 || $code >= 300 || !is_array($data["data"] ?? null)) {
        throw new \Exception(
            "Rentman HTTP " . $code . " · " . wp_parse_url($url, PHP_URL_PATH),
            $code,
        );
    }
    return $data;
}
function linkid($v)
{
    return absint(basename((string) (is_array($v) ? $v["id"] ?? 0 : $v)));
}
function active()
{
    return cfg("site") === hash("sha256", home_url("/")) && token();
}
add_action("before_woocommerce_init", function () {
    if (class_exists("Automattic\\WooCommerce\\Utilities\\FeaturesUtil")) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            "custom_order_tables",
            __FILE__,
            true,
        );
    }
});
add_action("plugins_loaded", function () {
    if (!class_exists("WooCommerce")) {
        return;
    }
    add_action("admin_menu", function () {
        add_menu_page(
            "Bremer Rentman",
            "Rentman",
            "manage_options",
            "brm",
            __NAMESPACE__ . "\\dashboard",
            "dashicons-update",
        );
    });
    add_action("admin_post_brm", __NAMESPACE__ . "\\adminpost");
    add_action("brm_tick", function () {
        $interval = (int)cfg("interval");
        if (!$interval || !active() || get_option("brm_run")) return;
        $hour = (int)wp_date("G");
        $today = wp_date("Y-m-d");
        $night = $hour >= 2 && $hour < 6 && get_option("brm_night") !== $today;
        $seconds = $interval === 15 ? 900 : $interval * 3600;
        if ($night || time() - get_option("brm_last", 0) >= $seconds) {
            start("sync", "", false, $night);
            if ($night && get_option("brm_run")) update_option("brm_night", $today, false);
        }
    });
    add_action("brm_step", __NAMESPACE__ . "\\step", 10, 2);
    add_action("action_scheduler_init", function () {
        if (!as_next_scheduled_action("brm_tick", [], "brm")) {
            as_schedule_recurring_action(
                time() + 300,
                900,
                "brm_tick",
                [],
                "brm",
                true,
            );
        }
    });
    shop();
});
register_deactivation_hook(__FILE__, function () {
    if (function_exists("as_unschedule_all_actions")) {
        as_unschedule_all_actions("brm_tick", [], "brm");
        as_unschedule_all_actions("brm_step", [], "brm");
    }
    delete_option("brm_run");
});
function adminpost()
{
    if (!current_user_can("manage_options")) {
        wp_die("Geen toegang");
    }
    check_admin_referer("brm");
    $p = wp_unslash($_POST);
    $op = $p["op"] ?? "";
    try {
        if ($op === "save") {
            if (get_option("brm_run")) {
                throw new \Exception("Stop eerst de import.");
            }
            $t = trim($p["key"] ?? "");
            if (!empty($p["forget"])) {
                delete_option("brm_key");
            } elseif ($t && !defined("BREMER_RENTMAN_TOKEN")) {
                if (!function_exists("sodium_crypto_secretbox")) {
                    throw new \Exception(
                        "Activeer PHP Sodium of gebruik de constante in wp-config.php.",
                    );
                }
                $n = random_bytes(24);
                update_option(
                    "brm_key",
                    base64_encode(
                        $n .
                            sodium_crypto_secretbox(
                                $t,
                                $n,
                                hash("sha256", wp_salt("auth"), true),
                            ),
                    ),
                    false,
                );
            }
            $c = [
                "site" => hash("sha256", home_url("/")),
                "location" => absint($p["location"] ?? 0),
                "interval" => absint($p["interval"] ?? 0),
                "page" => absint($p["page"] ?? 0),
            ];
            foreach (flags() as $k => $label) {
                $c[$k] = isset($p[$k]);
            }
            if ($c["strict"]) {
                $c["all"] = false;
            }
            if (!$c["strict"] || $t || !empty($p["forget"]) || !active()) {
                delete_option("brm_auto_clean");
            }
            delete_option("brm_plan");
            update_option("brm_config", $c, false);
            logline("Instellingen opgeslagen.");
        } elseif ($op === "disable_clean") {
            delete_option("brm_auto_clean");
            logline("Automatisch opschonen uitgezet.");
        } elseif (
            in_array($op, ["preview", "apply"], true) &&
            active() &&
            cfg("strict") &&
            current_user_can("delete_products") &&
            EMPTY_TRASH_DAYS
        ) {
            if (
                $op === "apply" &&
                (empty($p["confirm"]) ||
                    empty($p["approval"]) ||
                    $p["approval"] !==
                        (get_option("brm_plan")["token"] ?? null))
            ) {
                throw new \Exception("Bevestig eerst de actuele selectie.");
            }
            start(
                $op,
                sanitize_text_field($p["approval"] ?? ""),
                isset($p["future"]),
            );
        } elseif ($op === "test") {
            $r = api("/equipment?limit=1");
            logline(
                "Verbinding geslaagd. " .
                    (isset($r["data"][0]["price"])
                        ? "Prijsveld ontvangen."
                        : "Controleer rechten voor prijzen."),
            );
        } elseif ($op === "stop") {
            finish_run(get_option("brm_run", []), "stopped");
            logline("Import gestopt.");
        } elseif ($op === "page") {
            $id = wp_insert_post(
                [
                    "post_type" => "page",
                    "post_status" => "draft",
                    "post_title" => "Huurlijst",
                    "post_content" => "[bremer_huurlijst]",
                ],
                true,
            );
            if (is_wp_error($id)) {
                throw new \Exception("Pagina maken mislukt.");
            }
            $c = get_option("brm_config", []);
            $c["page"] = $id;
            update_option("brm_config", $c, false);
            logline("Conceptpagina gemaakt. Publiceer deze voor gebruik.");
        } elseif (in_array($op, ["run","full"], true) && active()) {
            start("sync", "", false, $op === "full");
        } elseif ($op === "send" && active() && cfg("export")) {
            send(absint($p["order"]));
        } else {
            throw new \Exception(
                "Controleer de instellingen en sla opnieuw op.",
            );
        }
    } catch (\Throwable $e) {
        logline($e->getMessage());
    }
    wp_safe_redirect(admin_url("admin.php?page=brm"));
    exit();
}
function flags()
{
    return [
        "strict" => "Uitsluitend webshopartikelen synchroniseren",
        "featured" => "Uitgelichte producten uit Rentman overnemen",
        "seo" => "Ingevulde SEO-velden uit Rentman overnemen in Yoast",
        "all" => "Ook materiaal zonder webshopvinkje als concept importeren",
        "publish" =>
            "Webshopartikelen direct publiceren (bij exclusieve selectie ook bestaande concepten)",
        "title" => "Bestaande titels overschrijven",
        "text" => "Bestaande webshopteksten overschrijven",
        "price" => "Basisprijzen bijwerken",
        "cats" => "Mapstructuur als categorieën bijwerken",
        "media" => "Webshopfoto’s en galerij bijwerken",
        "relations" => "Setinhoud en accessoires ophalen",
        "live" => "Beschikbaarheid controleren",
        "open" => "Huuraanvragen accepteren",
        "export" => "Aanvragen automatisch naar Rentman sturen",
    ];
}
function form($op, $label, $id = 0)
{
    echo '<form method="post" style="display:inline-block;margin:4px" action="' .
        esc_url(admin_url("admin-post.php")) .
        '">';
    wp_nonce_field("brm");
    echo '<input type="hidden" name="action" value="brm"><input type="hidden" name="order" value="' .
        absint($id) .
        '"><button class="button" name="op" value="' .
        esc_attr($op) .
        '">' .
        esc_html($label) .
        "</button></form>";
}
