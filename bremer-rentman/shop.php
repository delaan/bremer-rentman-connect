<?php
namespace BremerRM;
defined("ABSPATH") || exit();
function shop()
{
    add_action("init", function () {
        register_post_status("wc-brm-quote", [
            "label" => "Huuraanvraag",
            "public" => true,
            "show_in_admin_all_list" => true,
            "show_in_admin_status_list" => true,
            "label_count" => _n_noop("Huuraanvraag (%s)", "Huuraanvragen (%s)"),
        ]);
    });
    add_filter("wc_order_statuses", function ($s) {
        $s["wc-brm-quote"] = "Huuraanvraag";
        return $s;
    });
    add_filter(
        "woocommerce_is_purchasable",
        fn($yes, $p) => $p->get_meta("_brm_id") ? false : $yes,
        10,
        2,
    );
    add_filter(
        "woocommerce_product_add_to_cart_text",
        fn($txt, $p) => $p->get_meta("_brm_id") ? "Bekijk verhuur" : $txt,
        10,
        2,
    );
    add_action(
        "woocommerce_single_product_summary",
        __NAMESPACE__ . "\\panel",
        31,
    );
    add_shortcode("bremer_huurlijst", __NAMESPACE__ . "\\basket");
    add_shortcode("bremer_huurknop", function ($a) {
        ob_start();
        panel(absint($a["id"] ?? get_the_ID()));
        return ob_get_clean();
    });
    foreach (["wp_ajax_brm_shop", "wp_ajax_nopriv_brm_shop"] as $hook) {
        add_action($hook, __NAMESPACE__ . '\\request');
    }
}
function assets()
{
    wp_enqueue_style("brm", plugins_url("shop.css", __FILE__), [], "1.0");
    wp_enqueue_script("brm", plugins_url("shop.js", __FILE__), [], "1.0", true);
    wp_localize_script("brm", "BremerRM", [
        "url" => admin_url("admin-ajax.php"),
        "nonce" => wp_create_nonce("brm_shop"),
        "page" => cfg("page") ? get_permalink(cfg("page")) : "",
        "live" => active() && cfg("live"),
    ]);
}
function panel($pid = 0)
{
    $p = wc_get_product($pid ?: get_the_ID());
    if (!$p || !$p->get_meta("_brm_id")) {
        return;
    }
    assets();
    echo '<section class="brm" data-product="' .
        $p->get_id() .
        '"><strong>Huurperiode</strong>' .
        dates() .
        '<label>Aantal<input type="number" min="1" max="999" value="1" name="qty"></label><button type="button" data-add>Op huurlijst zetten</button><div role="status"></div></section>';
    foreach (
        [
            "equipmentsetscontent" => "In deze set",
            "accessories" => "Bijpassende accessoires",
        ]
        as $k => $label
    ) {
        $html = "";
        foreach ((array) ($p->get_meta("_brm_" . $k) ?: []) as $id => $q) {
            $i = lookup($id);
            if ($i && get_post_status($i) === "publish") {
                $html .=
                    "<li>" .
                    absint($q) .
                    ' × <a href="' .
                    esc_url(get_permalink($i)) .
                    '">' .
                    esc_html(get_the_title($i)) .
                    "</a></li>";
            }
        }
        if ($html) {
            echo "<h4>" . $label . "</h4><ul>" . $html . "</ul>";
        }
    }
}
function dates()
{
    return '<div class="brm-grid"><label>Ophalen<input type="datetime-local" name="start" required></label><label>Terugbrengen<input type="datetime-local" name="end" required></label></div><small>Nederlandse tijd · Beschikbaarheid onder voorbehoud</small><br>';
}
function basket()
{
    assets();
    ob_start();
    ?>
 <form class="brm" data-basket>
 <h3>Jouw huurlijst</h3><?= dates() ?>
 <div data-items></div><button type="button" data-check>Lijst bijwerken en beschikbaarheid controleren</button>
 <p>De getoonde basisprijzen zijn per stuk. Bremer bevestigt de huurprijs voor de hele periode in de offerte.</p>
 <?php if (active() && cfg("open")): ?>
 <h3>Jouw gegevens</h3><div class="brm-grid">
 <label>Naam<input name="customer" required maxlength="100" autocomplete="name"></label>
 <label>E-mail<input type="email" name="email" required maxlength="150" autocomplete="email"></label>
 <label>Telefoon<input name="phone" type="tel" required maxlength="35"></label>
 <label>Locatie<input name="venue" maxlength="120"></label></div>
 <label>Opmerkingen<textarea name="note" maxlength="1000"></textarea></label>
 <input hidden name="website" tabindex="-1" autocomplete="off">
 <button type="submit">Vrijblijvend aanvragen</button>
 <?php else: ?><p>Online aanvragen is momenteel gesloten.</p><?php endif; ?>
 <div role="status"></div></form>
 <?php return ob_get_clean();
}
function period($raw)
{
    $tz = new \DateTimeZone("Europe/Amsterdam");
    $dates = [];
    foreach (["start", "end"] as $key) {
        $v = $raw[$key] ?? "";
        $d = \DateTimeImmutable::createFromFormat("!Y-m-d\TH:i", $v, $tz);
        if (!$d || $d->format("Y-m-d\TH:i") !== $v) {
            throw new \Exception("Kies beide tijdstippen.");
        }
        $dates[] = $d;
    }
    [$a, $b] = $dates;
    if (
        $a->getTimestamp() < time() - 60 ||
        $a >= $b ||
        $b > $a->modify("+3 months")
    ) {
        throw new \Exception(
            "Kies een toekomstige periode van maximaal drie maanden.",
        );
    }
    return [$a->format(DATE_ATOM), $b->format(DATE_ATOM)];
}
function available($ids, $start, $end)
{
    $args = [
        "equipment" => array_values(array_unique($ids)),
        "start" => $start,
        "end" => $end,
    ];
    if (cfg("location")) {
        $args["stocklocation"] = (int) cfg("location");
    }
    $out = [];
    if (get_transient("brm_av_gate")) {
        throw new \Exception("Beschikbaarheidscontrole bezet.");
    }
    set_transient("brm_av_gate", 1, 1);
    $res = api("/equipment/:getAvailability", $args);
    foreach ($res["data"] as $row) {
        $id = linkid($row["equipment"]);
        if (
            cfg("location") &&
            linkid($row["stock_location"]) != (int) cfg("location")
        ) {
            continue;
        }
        if (isset($out[$id])) {
            throw new \Exception("Kies een magazijn in de instellingen.");
        }
        if (isset($row["max_available_with_options"])) {
            $out[$id] = max(0, (int) $row["max_available_with_options"]);
        }
    }
    return $out;
}
function request()
{
    check_ajax_referer("brm_shop", "nonce");
    try {
        $raw = wp_unslash($_POST);
        $submit = ($raw["mode"] ?? "") === "submit";
        $ip = md5(($_SERVER["REMOTE_ADDR"] ?? "") . wp_salt());
        $limit = "brm_" . ($submit ? "send" : "read") . $ip;
        $hits = (int) get_transient($limit);
        if ($hits >= ($submit ? 5 : 50) || !empty($raw["website"])) {
            throw new \Exception("Probeer het over enkele minuten opnieuw.");
        }
        set_transient($limit, $hits + 1, $submit ? 600 : 60);
        $list = json_decode($raw["items"] ?? "", true);
        if (!$list || !is_array($list) || count($list) > 25) {
            throw new \Exception("Kies 1 tot 25 verschillende producten.");
        }
        $items = $ids = $lines = [];
        foreach ($list as $pid => $qty) {
            $w = wc_get_product(absint($pid));
            if (
                !$w ||
                $w->get_status() !== "publish" ||
                post_password_required($w->get_id()) ||
                !($id = absint($w->get_meta("_brm_id"))) ||
                !is_int($qty) ||
                $qty < 1 ||
                $qty > 999
            ) {
                throw new \Exception(
                    "Controleer je producten en aantallen of wis de lijst.",
                );
            }
            $items[$id] = [$w, $qty];
            $ids[] = $id;
        }
        $amounts = [];
        $valid = false;
        try {
            [$start, $end] = period($raw);
            $valid = true;
        } catch (\Exception $e) {
            if ($submit) {
                throw $e;
            }
        }
        if ($valid && active() && cfg("live")) {
            try {
                $amounts = available($ids, $start, $end);
            } catch (\Throwable $e) {
                if ($submit) {
                    logline("Controle aanvraag · " . $e->getMessage());
                }
            }
        }
        $uncertain = false;
        foreach ($items as $id => [$w, $qty]) {
            $status = !isset($amounts[$id])
                ? "Op aanvraag"
                : ($amounts[$id] < $qty
                    ? "Onvoldoende beschikbaar · overleg nodig"
                    : "Beschikbaar onder voorbehoud");
            if (!isset($amounts[$id]) || $amounts[$id] < $qty) {
                $uncertain = true;
            }
            $lines[] = [
                "pid" => $w->get_id(),
                "name" => $w->get_name(),
                "status" => $status,
                "price" =>
                    $w->get_price() === ""
                        ? "Prijs op aanvraag"
                        : html_entity_decode(
                            wp_strip_all_tags(
                                wc_price(wc_get_price_to_display($w)),
                            ),
                        ),
            ];
        }
        if (!$submit) {
            wp_send_json_success($lines);
        }
        if (!active() || !cfg("open")) {
            throw new \Exception("Aanvragen is gesloten.");
        }
        $name = sanitize_text_field($raw["customer"] ?? "");
        $email = sanitize_email($raw["email"] ?? "");
        $phone = sanitize_text_field($raw["phone"] ?? "");
        if (!$name || !is_email($email) || !$phone) {
            throw new \Exception("Vul je contactgegevens in.");
        }
        $key = "brm_dup_" . md5($email . $start . $end . wp_json_encode($list));
        if (get_transient($key) || !add_option($key, 1, "", false)) {
            throw new \Exception("Deze aanvraag is al ingediend.");
        }
        try {
            $o = new \WC_Order();
            $o->set_status("brm-quote");
            $o->set_created_via("bremer-rentman");
            $o->set_billing_first_name($name);
            $o->set_billing_email($email);
            $o->set_billing_phone($phone);
            $o->set_customer_note(
                substr(sanitize_textarea_field($raw["note"] ?? ""), 0, 1000),
            );
            $o->update_meta_data("_brm_period", [$start, $end]);
            $o->update_meta_data(
                "_brm_venue",
                sanitize_text_field($raw["venue"] ?? ""),
            );
            $o->update_meta_data("_brm_state", "Lokaal");
            foreach ($items as $id => [$w, $qty]) {
                $item = new \WC_Order_Item_Product();
                $item->set_product($w);
                $item->set_quantity($qty);
                $item->add_meta_data("_brm_id", $id);
                $o->add_item($item);
            }
            $oid = $o->save();
            if (!$oid) {
                throw new \Exception("Opslaan mislukt.");
            }
            set_transient($key, $oid, 900);
        } finally {
            delete_option($key);
        }
        $note =
            $start .
            " – " .
            $end .
            " · " .
            $o->get_meta("_brm_venue") .
            " · " .
            ($uncertain
                ? "Beschikbaarheid controleren"
                : "Voorlopig beschikbaar");
        $o->add_order_note($note);
        $o->update_meta_data(
            "_brm_check",
            $uncertain ? "Controleer beschikbaarheid. " : "",
        );
        $o->save();
        if (cfg("export")) {
            send($oid);
        }
        wp_mail(
            get_option("admin_email"),
            "Huuraanvraag #" . $oid,
            $note . "\n" . $o->get_edit_order_url(),
        );
        wp_send_json_success(
            "Bedankt! Je aanvraag #" .
                $oid .
                " is ontvangen. Bremer bevestigt prijs en beschikbaarheid apart.",
        );
    } catch (\Throwable $e) {
        wp_send_json_error(
            get_class($e) === "Exception"
                ? $e->getMessage()
                : "Aanvraag niet afgerond. Neem contact op met Bremer.",
        );
    }
}
function send($oid)
{
    $lock = "brm_sending_" . $oid;
    if (!add_option($lock, 1, "", false)) {
        return;
    }
    try {
        $o = wc_get_order($oid);
        if (
            !$o ||
            $o->get_meta("_brm_state") !== "Lokaal" ||
            !$o->has_status("brm-quote")
        ) {
            return;
        }
        [$a, $b] = $o->get_meta("_brm_period");
        $o->update_meta_data("_brm_state", "Bezig");
        $o->save();
        try {
            $data = [
                "name" => "Webshop #" . $oid,
                "external_reference" => $oid,
                "contact_name" => $o->get_billing_first_name(),
                "contact_person_email" => $o->get_billing_email(),
                "contact_phone" => $o->get_billing_phone(),
                "location_name" => $o->get_meta("_brm_venue"),
                "remark" =>
                    $o->get_meta("_brm_check") . $o->get_customer_note(),
                "planperiod_start" => $a,
                "planperiod_end" => $b,
                "usageperiod_start" => $a,
                "usageperiod_end" => $b,
            ];
            $rid = absint(api("/projectrequests", $data)["data"]["id"] ?? 0);
            if (!$rid) {
                throw new \Exception("Geen aanvraag-ID.");
            }
            $o->update_meta_data("_brm_request", $rid);
            $o->save();
            foreach ($o->get_items() as $line) {
                $q = $line->get_quantity();
                api("/projectrequests/" . $rid . "/projectrequestequipment", [
                    "linked_equipment" =>
                        "/equipment/" . absint($line->get_meta("_brm_id")),
                    "quantity" => $q,
                    "quantity_total" => $q,
                    "name" => $line->get_name(),
                ]);
            }
            $state = "Verstuurd #" . $rid;
        } catch (\Throwable $e) {
            $state =
                "Controle nodig · " .
                ($rid ?? "onbekend") .
                " · " .
                $e->getMessage();
            logline("Aanvraag #" . $oid . " " . $state);
        }
        $o->update_meta_data("_brm_state", $state);
        $o->save();
        $o->add_order_note($state);
    } finally {
        delete_option($lock);
    }
}
