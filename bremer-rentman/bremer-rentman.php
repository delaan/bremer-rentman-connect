<?php
/**
 * Plugin Name: Bremer Rentman Connect
 * Description: Verhuurcatalogus, beschikbaarheid en huuraanvragen voor WooCommerce.
 * Version: 1.1.0
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Requires Plugins: woocommerce
 * Author: Bremer Media & Events
 * Update URI: https://github.com/#bremer-rentman
 */
namespace BremerRM;
defined("ABSPATH") || exit();
require __DIR__ . "/sync.php";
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
        if (
            active() &&
            cfg("interval") &&
            !get_option("brm_run") &&
            time() - get_option("brm_last", 0) >= 3600 * (int) cfg("interval")
        ) {
            start();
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
            update_option("brm_config", $c, false);
            logline("Instellingen opgeslagen.");
        } elseif ($op === "test") {
            $r = api("/equipment?limit=1");
            logline(
                "Verbinding geslaagd. " .
                    (isset($r["data"][0]["price"])
                        ? "Prijsveld ontvangen."
                        : "Controleer rechten voor prijzen."),
            );
        } elseif ($op === "stop") {
            delete_option("brm_run");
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
        } elseif ($op === "run" && active()) {
            start();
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
        "all" => "Ook materiaal zonder webshopvinkje als concept importeren",
        "publish" => "Nieuwe artikelen met webshopvinkje direct publiceren",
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
function dashboard()
{
    $r = get_option("brm_run");
    echo '<div class="wrap"><h1>Bremer Rentman Connect</h1><p>' .
        esc_html(
            active()
                ? "Sleutel ingesteld op dit domein"
                : "Pauze · sleutel controleren en opslaan op dit domein",
        ) .
        "</p>";
updates_panel();
    form("test", "Verbinding testen");
    form($r ? "stop" : "run", $r ? "Stop import" : "Nu synchroniseren");
    if ($r) {
        echo "<p>" .
            esc_html(
                $r["stage"] .
                    " · " .
                    $r["count"] .
                    " producten verwerkt · " .
                    $r["errors"] .
                    " fouten",
            ) .
            "</p>";
    }
    echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr));gap:20px"><div><h2>Instellingen</h2><form method="post" action="' .
        esc_url(admin_url("admin-post.php")) .
        '">';
    wp_nonce_field("brm");
    echo '<input type="hidden" name="action" value="brm">API-token<br><input type="password" class="regular-text" autocomplete="new-password" name="key" placeholder="Leeg laten om te behouden"><br><label><input type="checkbox" name="forget"> Opgeslagen sleutel wissen</label><p>Magazijn-ID <input type="number" min="0" name="location" value="' .
        absint(cfg("location")) .
        '"> 0 bij één magazijn</p>Synchroniseren <select name="interval">';
    foreach (
        [0 => "Handmatig", 1 => "Elk uur", 6 => "Elke 6 uur", 24 => "Dagelijks"]
        as $k => $v
    ) {
        echo '<option value="' .
            $k .
            '" ' .
            selected((int) cfg("interval"), $k, false) .
            ">" .
            $v .
            "</option>";
    }
    echo "</select><p>Huurlijst ";
    wp_dropdown_pages([
        "name" => "page",
        "selected" => cfg("page"),
        "show_option_none" => "Kies een pagina",
        "option_none_value" => 0,
        "post_status" => ["publish", "draft"],
    ]);
    echo "</p>";
    foreach (flags() as $k => $label) {
        echo '<p><label><input type="checkbox" name="' .
            $k .
            '" ' .
            checked((bool) cfg($k), true, false) .
            "> " .
            $label .
            "</label></p>";
    }
    echo '<button class="button button-primary" name="op" value="save">Opslaan op dit domein</button></form><p>Gebruik [bremer_huurlijst] in BeBuilder of maak een pagina.</p>';
    form("page", "Conceptpagina maken");
    echo "</div><div><h2>Laatste aanvragen</h2>";
    foreach (
        wc_get_orders([
            "type" => "shop_order",
            "limit" => 15,
            "meta_key" => "_brm_state",
            "meta_compare" => "EXISTS",
        ])
        as $o
    ) {
        $state = $o->get_meta("_brm_state");
        if (!$state) {
            continue;
        }
        echo '<p><a href="' .
            esc_url($o->get_edit_order_url()) .
            '">#' .
            $o->get_id() .
            "</a> " .
            esc_html($state) .
            "</p>";
        if ($state === "Lokaal" && cfg("export")) {
            form("send", "Doorsturen", $o->get_id());
        }
    }
    echo "<h2>Logboek</h2>";
    foreach (get_option("brm_log", []) as $l) {
        echo "<p>" . esc_html($l) . "</p>";
    }
    echo "</div></div></div>";
}
