<?php
namespace BremerRM;
defined("ABSPATH") || exit();
function shop_flag($a)
{
    if (
        !is_int($a["id"] ?? null) ||
        $a["id"] < 1 ||
        !is_bool($a["in_shop"] ?? null) ||
        !is_bool($a["in_archive"] ?? null) ||
        !is_bool($a["temporary"] ?? null) ||
        !in_array($a["rental_sales"] ?? "", ["Rental", "Sale"], true)
    ) {
        throw new \RuntimeException(
            "Onvolledige Rentman-gegevens. Controle afgebroken.",
            403,
        );
    }
    return $a["in_shop"] &&
        !$a["in_archive"] &&
        !$a["temporary"] &&
        $a["rental_sales"] === "Rental";
}
function plan_cleanup($flags)
{
    global $wpdb;
    $rows = $wpdb->get_results(
        "SELECT p.ID,m.meta_value AS rid FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON p.ID=m.post_id AND m.meta_key='_brm_id' WHERE p.post_type='product' AND p.post_status IN ('publish','draft','private','future','pending') ORDER BY p.ID",
    );
    if ($wpdb->last_error || !$flags) {
        throw new \RuntimeException(
            "Geen betrouwbare telling. Opschoning afgebroken.",
            403,
        );
    }
    $items = [];
    $keep = 0;
    $manual = 0;
    $seen = [];
    foreach ($rows as $row) {
        if ($row->rid === null) {
            $manual++;
            continue;
        }
        $id = (int) $row->rid;
        if (!$id || isset($seen[$id]) || !isset($flags[$id])) {
            throw new \RuntimeException(
                "Ontbrekende of dubbele koppeling bij product #" .
                    $row->ID .
                    ". Geen opschoning.",
                403,
            );
        }
        $seen[$id] = 1;
        if ($flags[$id]) {
            $keep++;
        } else {
            $items[(int) $row->ID] = $id;
        }
    }
    return compact("items", "keep", "manual");
}
function clean_step(&$r)
{
    $res = api($r["url"] ?: "/equipment?limit=100");
    foreach ($res["data"] as $a) {
        $flag = shop_flag($a);
        if (isset($r["flags"][$a["id"]])) {
            throw new \RuntimeException(
                "Dubbel Rentman-ID. Opschoning geblokkeerd.",
                403,
            );
        }
        $r["flags"][$a["id"]] = $flag;
    }
    $r["url"] = $res["next_page_url"] ?? "";
    $r["scanned"] = count($r["flags"] ?? []);
    if ($r["url"] || (get_option("brm_run")["id"] ?? "") !== $r["id"]) {
        return;
    }
    $plan = plan_cleanup($r["flags"] ?? []);
    if ($r["mode"] === "preview") {
        $plan["token"] = wp_generate_uuid4();
        $plan["expires"] = time() + 1800;
        update_option("brm_plan", $plan, false);
        $r["result"] =
            count($plan["items"]) .
            " kandidaten · controleer het tabblad Opschonen.";
        logline($r["result"]);
        finish_run($r, "done");
        return;
    }
    if (!EMPTY_TRASH_DAYS) {
        throw new \RuntimeException(
            "Prullenbak uitgeschakeld. Niets verwijderd.",
            403,
        );
    }
    if ($r["mode"] === "apply") {
        $old = get_option("brm_plan");
        if (
            !$old ||
            $old["token"] !== $r["approval"] ||
            $old["expires"] < time() ||
            $old["items"] !== $plan["items"]
        ) {
            throw new \RuntimeException(
                "Selectie gewijzigd of verlopen. Maak een nieuw overzicht.",
                403,
            );
        }
    } elseif (
        !get_option("brm_auto_clean") ||
        !in_array(true, $r["flags"], true)
    ) {
        throw new \RuntimeException(
            "Automatisch opschonen geblokkeerd. Controleer de webshopselectie.",
            403,
        );
    }
    delete_option("brm_plan");
    $r["targets"] = $plan["items"];
    $r["removed"] = 0;
    $r["stage"] = "trash";
    $r["total"] = count($r["targets"]);
    unset($r["flags"]);
}
function trash_step(&$r)
{
    if (
        !EMPTY_TRASH_DAYS ||
        !cfg("strict") ||
        ($r["mode"] === "auto" && !get_option("brm_auto_clean"))
    ) {
        throw new \RuntimeException("Opschoning geblokkeerd.", 403);
    }
    foreach (array_slice($r["targets"], 0, 20, true) as $pid => $rid) {
        if ((get_option("brm_run")["id"] ?? "") !== $r["id"]) {
            return;
        }
        if (
            get_post_type($pid) === "product" &&
            (int) get_post_meta($pid, "_brm_id", true) === $rid &&
            get_post_status($pid) !== "trash"
        ) {
            if (wp_trash_post($pid) && get_post_status($pid) === "trash") {
                update_post_meta($pid, "_brm_removed", $rid);
                $r["removed"]++;
            } else {
                $r["errors"]++;
                logline("Niet verplaatst: #" . $pid);
            }
        }
        unset($r["targets"][$pid]);
    }
    if (!$r["targets"]) {
        if ($r["mode"] === "apply" && !$r["errors"]) {
            update_option("brm_auto_clean", !empty($r["future"]), false);
        }
        $r["result"] =
            $r["removed"] . " producten naar de prullenbak verplaatst.";
        logline($r["result"]);
        finish_run($r, "done");
    }
}
function cleanup_panel()
{
    $plan = get_option("brm_plan");
    echo "<section><h2>Webshop opschonen</h2>";
    if (!current_user_can("delete_products")) {
        echo "<p>Je mist rechten om producten te verwijderen.</p></section>";
        return;
    }
    if (!cfg("strict") || !active()) {
        echo "<p>Activeer eerst Uitsluitend webshopartikelen synchroniseren bij Instellingen en controleer de API-sleutel.</p></section>";
        return;
    }
    echo "<p>Alleen gekoppelde producten buiten de Rentman-webshopselectie komen in aanmerking. De controle wijzigt niets.</p>";
    if (!EMPTY_TRASH_DAYS) {
        echo "<p>Schakel eerst de WordPress-prullenbak in.</p></section>";
        return;
    }
    echo "<p>WordPress kan producten na " .
        absint(EMPTY_TRASH_DAYS) .
        " dagen definitief verwijderen. Herstel op hetzelfde product-ID kan alleen zolang het product in de prullenbak staat.</p>";
    if (get_option("brm_auto_clean")) {
        echo "<p>Automatisch opschonen staat aan.</p>";
        form("disable_clean", "Automatisch opschonen uitzetten");
    }
    if (get_option("brm_run")) {
        echo '<p>Bezig. <a href="#home">Bekijk de voortgang</a></p></section>';
        return;
    }
    form("preview", "Webshop controleren");
    if ($plan && $plan["expires"] >= time()) {
        echo "<p>Deze selectie is geldig tot " .
            esc_html(wp_date("H:i", $plan["expires"])) .
            ". Na bevestiging controleert Rentman Connect de selectie opnieuw.</p>";
        $n = count($plan["items"]);
        foreach (
            [
                "Gekoppeld" => $n + $plan["keep"],
                "Behouden" => $plan["keep"],
                "Naar prullenbak" => $n,
                "Zonder koppeling · ongemoeid" => $plan["manual"],
            ]
            as $name => $number
        ) {
            echo '<div class="bline">' .
                $name .
                "<b>" .
                absint($number) .
                "</b></div>";
        }
        if ($n) {
            echo '<details><summary>Bekijk de selectie</summary><div style="max-height:300px;overflow:auto">';
            foreach ($plan["items"] as $pid => $rid) {
                echo "<p>#" .
                    absint($pid) .
                    " · " .
                    esc_html(get_the_title($pid)) .
                    " · Rentman " .
                    absint($rid) .
                    "</p>";
            }
            echo "</div></details>";
        }
        echo '<form method="post" action="' .
            esc_url(admin_url("admin-post.php")) .
            '">';
        wp_nonce_field("brm");
        echo '<input type="hidden" name="action" value="brm"><input type="hidden" name="approval" value="' .
            esc_attr($plan["token"]) .
            '"><label><input type="checkbox" name="future" ' .
            checked((bool) get_option("brm_auto_clean"), true, false) .
            '> Ook na volgende geslaagde imports automatisch opschonen zonder nieuwe bevestiging</label><label><input type="checkbox" required name="confirm"> Ik bevestig deze selectie van ' .
            $n .
            ' producten.</label><button class="button button-primary" name="op" value="apply">' .
            ($n ? $n . " naar prullenbak verplaatsen" : "Keuze bevestigen") .
            "</button></form>";
    }
    echo "</section>";
}
