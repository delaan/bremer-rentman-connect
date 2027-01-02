<?php
namespace BremerRM;
defined("ABSPATH") || exit();
add_action("admin_enqueue_scripts", function ($hook) {
    if ($hook !== "toplevel_page_brm") {
        return;
    }
    wp_enqueue_style(
        "brm-admin",
        plugins_url("admin.css", __FILE__),
        [],
        "1.3.0",
    );
    wp_enqueue_script(
        "brm-admin",
        plugins_url("admin.js", __FILE__),
        [],
        "1.3.0",
        true,
    );
    wp_localize_script("brm-admin", "brmView", [
        "nonce" => wp_create_nonce("brm_status"),
        "upgrade" => current_user_can("update_plugins") ? wp_create_nonce("updates") : "",
        "file" => FILE_ID,
        "endpoint" => admin_url("admin-ajax.php"),
    ]);
});
function snapshot()
{
    $current = get_option("brm_run");
    $r = $current ?: get_option("brm_summary", []);
    $state = $current ? "running" : $r["state"] ?? "idle";
    $stage = $r["stage"] ?? "";
    $age = time() - ($r["changed"] ?? time());
    $total = $r["total"] ?? null;
    $ready =
        max(0, ($r["count"] ?? 0) - count($r["pending"] ?? [])) +
        ($r["failed"] ?? 0) +
        ($r["conflicts"] ?? 0);
    $pct =
        $state === "done"
            ? 100
            : ($stage === "counting" || !$total
                ? null
                : min(99, (int) floor((100 * $ready) / $total)));
    if ($stage === "review" && $current) {
        $pct = null;
    }
    if ($stage === "trash" && $current) {
        $pct = $total
            ? min(99, (int) ((100 * ($r["removed"] ?? 0)) / $total))
            : 0;
    }
    $duration = max(0, ($r["ended"] ?? time()) - ($r["started"] ?? time()));
    $phase =
        [
            "counting" => "Catalogus tellen",
            "review" => "Webshop controleren",
            "trash" => "Naar prullenbak verplaatsen",
            "folders" => "Categorieën ophalen",
            "equipment" => "Producten vergelijken",
            "files" => "Productdetails verwerken",
        ][$stage] ?? "Startklaar";
    $label = [
        "running" => $phase,
        "idle" => "Klaar voor de eerste import",
        "done" => "Import afgerond",
        "failed" => "Import afgebroken",
        "stopped" => "Import gestopt",
    ][$state];
    $note =
        $stage === "counting"
            ? ($r["scanned"] ?? 0) . " materiaalregels bekeken"
            : ($total !== null
                ? $ready . " van " . $total . " artikelen afgehandeld"
                : ($r["count"] ?? 0) . " producten verwerkt");
    if ($current && in_array($stage, ["equipment","files"], true)) {
        $checked = (int) ($r["compared"] ?? 0);
        $size = isset($r["focus"]) ? $checked + count($r["focus"]) : ($r["scanned"] ?? 0);
        $note = $checked . " van " . $size . " vergeleken · " . $ready . " van " . $total . " afgehandeld";
        if ($stage === "files" && !empty($r["pending"])) {
            $note .= " · " . get_the_title($r["pending"][0]);
        }
        if ($size) {
            $done = max(0, $checked - count($r["pending"] ?? []));
            $pct = min(99, (int) floor(100 * ($checked + $done) / (2 * $size)));
        }
    }
    if ($current && !empty($r["quick"]) && in_array($stage, ["equipment","files"], true)) {
        $size = $r["total"];
        $pct = $r["url"] || !$size ? null : min(99,(int)floor(100*$ready/$size));
        $note = $r["scanned"] . " materiaalregels bekeken · " . $r["same"] . " ongewijzigd · " . $ready . " afgehandeld";
    }
    if ($state === "done") {
        $note =
            ($r["count"] ?? 0) .
            " producten gecontroleerd · " .
            wp_date("d-m-Y H:i", $r["ended"]);
    }
    if ($stage === "review") {
        $note = ($r["scanned"] ?? 0) . " materiaalregels gecontroleerd";
    }
    if ($stage === "trash") {
        $note = ($r["removed"] ?? 0) . " van " . $total . " verplaatst";
    }
    if (isset($r["result"])) {
        $label =
            $stage === "review" ? "Controle afgerond" : "Opschoning afgerond";
        $note = $r["result"];
    }
    if ($state === "idle") {
        $note = "Kies je importinstellingen en start de synchronisatie.";
    }
    if ($current && !empty($r["retry"])) {
        $label = "Nieuwe poging ingepland";
    }
    if ($current && $age > 300) {
        $label = "Al " . floor($age / 60) . " min geen voortgang";
    }
    $metrics = [];
    foreach (
        ["count", "new", "existing", "same", "hidden", "photos", "conflicts", "errors"]
        as $k
    ) {
        $metrics[$k] = (int) ($r[$k] ?? 0);
    }
    return [
        "active" => (bool) $current,
        "label" => $label,
        "pct" => $pct,
        "note" => $note,
        "duration" => sprintf(
            "%02d:%02d:%02d",
            intdiv($duration, 3600),
            intdiv($duration, 60) % 60,
            $duration % 60,
        ),
        "metrics" => $metrics,
        "log" => get_option("brm_log", []),
        "status" => $current
            ? "Laatste activiteit " . max(0, $age) . " sec geleden"
            : ($state === "idle"
                ? "Nog geen import"
                : "Laatste import"),
        "stale" => $current && $age > 300,
    ];
}
add_action("wp_ajax_brm_status", function () {
    check_ajax_referer("brm_status", "nonce");
    if (!current_user_can("manage_options")) {
        wp_send_json_error([], 403);
    }
    wp_send_json_success(snapshot());
});
function ico($name)
{
    return '<svg class="bico" aria-hidden="true"><use href="#brm-' .
        esc_attr($name) .
        '"></use></svg>';
}
function dashboard()
{
    $s = snapshot();
    $on = $s["active"];
    $interval = (int) cfg("interval");
    $tabs = [
        "home" => ["chart-pie", "Overzicht"],
        "settings" => ["gear", "Instellingen"],
        "cleanup" => ["boxes-stacked", "Opschonen"],
        "orders" => ["receipt", "Aanvragen"],
        "log" => ["list-check", "Logboek"],
        "updates" => ["cloud-arrow-down", "Updates"],
    ];
    if (!current_user_can("update_plugins") || is_multisite()) {
        unset($tabs["updates"]);
    }
    readfile(__DIR__ . "/icons.svg");
    ?>
 <div class="wrap" id="brmx" data-active="<?= $on ? 1 : 0 ?>">
 <header><div><h1>Bremer Rentman Connect</h1></div>
 <span class="btag"><?= active()
     ? "Sleutel ingesteld"
     : "Koppeling gepauzeerd" ?> · v<?= esc_html(
     installed_version(),
 ) ?></span></header>
 <nav><?php foreach (
     $tabs
     as $k => [$icon, $title]
 ): ?><a href="#<?= $k ?>" <?= $k === "home"
    ? 'aria-current="page"'
    : "" ?>><?= ico($icon) . $title ?></a><?php endforeach; ?></nav>
 <article id="brm-home">
 <div class="bhero">
 <div class="bring" style="--pct:<?= $s["pct"] ??
     0 ?>" role="progressbar" aria-label="Importvoortgang" aria-valuemin="0" aria-valuemax="100" <?= $s[
    "pct"
] !== null
    ? 'aria-valuenow="' . $s["pct"] . '"'
    : "" ?>><div><strong><?= $s["pct"] === null
    ? "—"
    : $s["pct"] . "%" ?></strong><small>Voortgang</small></div></div>
 <div class="btext"><small><i></i> SYNCHRONISATIE</small><h2 data-field="label"><?= esc_html(
     $s["label"],
 ) ?></h2><p data-field="note"><?= esc_html($s["note"]) ?></p><span><?= ico(
    "clock",
) ?> <span data-field="duration"><?= $s[
     "duration"
 ] ?></span> · <span data-field="status"><?= esc_html(
    $s["status"],
) ?></span></span></div>
 <div class="bact"><?php form(
     $on ? "stop" : "run",
     $on ? "Import stoppen" : "Snel synchroniseren",
 ); form("full", "Volledig synchroniseren"); ?><a href="<?= esc_url(
    admin_url("edit.php?post_type=product"),
) ?>">Bekijk producten <?= ico("arrow-up-right-from-square") ?></a></div>
 </div>
 <p class="bnotice" role="status"></p>
 <div class="bstats"><?php foreach (
     [
         "count" => ["cube", "Gecontroleerd"],
         "new" => ["plus", "Nieuw"],
         "existing" => ["link", "Bijgewerkt"],
         "same" => ["cube", "Ongewijzigd"],
         "hidden" => ["link", "Offline gezet"],
         "photos" => ["image", "Fotokoppelingen"],
         "conflicts" => ["boxes-stacked", "Conflicten"],
         "errors" => ["triangle-exclamation", "Fouten"],
     ]
     as $k => [$icon, $title]
 ): ?>
 <div><?= ico($icon) ?><strong data-field="<?= $k ?>"><?= $s["metrics"][
    $k
] ?></strong><span><?= $title ?></span></div><?php endforeach; ?></div>
 <div class="bcols"><section><div class="bhead"><h2>Recente activiteit</h2><a href="#log">Alle meldingen →</a></div><?php activity(
     $s,
     5,
 ); ?></section>
 <section><div class="bhead"><h2>Importprofiel</h2><a href="#settings">Wijzigen</a></div>
 <?php foreach (
     [
         "Planning" => $interval
             ? ($interval === 15 ? "Elke 15 minuten" : ($interval === 1
                 ? "Elk uur"
                 : "Elke " . $interval . " uur"))
             : "Handmatig",
         "Selectie" => cfg("all") ? "Alle verhuurartikelen" : "Webshopselectie",
         "Nieuwe producten" => cfg("publish")
             ? "Publicatie aan"
             : "Als concept",
         "Foto’s" => cfg("media") ? "Aan" : "Uit",
         "Huuraanvragen" => cfg("open") ? "Open" : "Gesloten",
     ]
     as $k => $v
 ) {
     echo '<div class="bline">' . $k . "<b>" . $v . "</b></div>";
 } ?>
 </section></div><p class="bfoot">Bij een actieve import vernieuwen de cijfers elke 5 seconden. De telling omvat ook overgeslagen artikelen. <a href="<?= esc_url(
     admin_url("admin.php?page=wc-status&tab=action-scheduler&s=brm_step"),
 ) ?>">Bekijk de wachtrij →</a></p></article>
 <article id="brm-settings" hidden>
 <?php if ($on) {
     echo '<p class="blocked">Je kunt instellingen wijzigen zodra de import is afgerond.</p>';
 } ?>
 <form id="brm-config" action="<?= esc_url(
     admin_url("admin-post.php"),
 ) ?>" method="post"><?php wp_nonce_field(
    "brm",
); ?><input type="hidden" name="action" value="brm">
 <fieldset <?= $on
     ? "disabled"
     : "" ?>><div class="bcols"><section><h2>Verbinding</h2>
 <label>API-token<input name="key" type="password" placeholder="Leeg laten om te behouden" autocomplete="new-password"></label>
 <label class="btog">Opgeslagen sleutel wissen<input type="checkbox" name="forget"></label>
 <label>Magazijn-ID · 0 bij één magazijn<input name="location" type="number" min="0" value="<?= absint(
     cfg("location"),
 ) ?>"></label>
 <label>Planning<select name="interval"><?php foreach (
     [0 => "Handmatig", 15 => "Elke 15 minuten", 1 => "Elk uur", 6 => "Elke 6 uur", 24 => "Dagelijks"]
     as $k => $v
 ) {
     echo '<option value="' .
         $k .
         '" ' .
         selected($interval, $k, false) .
         ">" .
         $v .
         "</option>";
 } ?></select></label>
 <p>Bij automatische planning controleert de plugin tussen 02.00 en 06.00 uur ook alle foto’s en sets. Kies Volledig synchroniseren om dat direct te doen.</p>
 </section><section><h2>Producten en inhoud</h2><p>Met de exclusieve selectie synchroniseer je alleen actieve verhuurartikelen met In webshop op Ja. Voor de prullenbak is een aparte bevestiging nodig via <a href="#cleanup">Opschonen</a>.</p><?php toggles(
     [
         "strict",
         "all",
         "seo",
         "featured",
         "publish",
         "title",
         "text",
         "price",
         "cats",
         "media",
         "relations",
     ],
 ); ?></section>
 <section><h2>Huurlijst</h2><label>Pagina<?php wp_dropdown_pages([
     "name" => "page",
     "selected" => cfg("page"),
     "show_option_none" => "Kies een pagina",
     "option_none_value" => 0,
     "post_status" => ["publish", "draft"],
 ]); ?></label><p>Gebruik de shortcode <code>[bremer_huurlijst]</code>.</p><?php toggles(
    ["live", "open", "export"],
); ?></section>
 <section><h2>Dubbele producten voorkomen</h2><p>De koppeling gebruikt het unieke Rentman-ID. Als een ander artikel hetzelfde artikelnummer gebruikt, wordt het overgeslagen. Je vindt de betrokken nummers in het logboek.</p><p>Een product zonder artikelnummer kan alleen op Rentman-ID worden herkend. Controleer bestaande handmatig ingevoerde artikelen zonder nummer zelf.</p></section></div>
 </fieldset></form>
 <section class="brm-actions" aria-label="Instellingen en hulpmiddelen">
 <div><h2>Instellingen opslaan</h2><p>De wijzigingen gelden voor dit domein.</p></div>
 <button form="brm-config" class="button button-primary" name="op" value="save" <?= disabled($on, true, false) ?>>Opslaan</button>
 <div class="brm-tools">
 <?php
 form("test", "Verbinding testen");
 form("page", "Conceptpagina maken");
 ?></div></section></article>
 <article id="brm-cleanup" hidden><?php cleanup_panel(); ?></article>
 <article id="brm-log" hidden><section><h2>Logboek</h2><?php activity(
     $s,
     60,
 ); ?></section></article>
 <article id="brm-updates" hidden><?php updates_panel(); ?></article>
 <article id="brm-orders" hidden><section><h2>Laatste aanvragen</h2>
 <?php
 $found = false;
 foreach (
     wc_get_orders([
         "type" => "shop_order",
         "limit" => 15,
         "status" => ["brm-quote"],
     ])
     as $o
 ) {
     $state = $o->get_meta("_brm_state");
     if (!$state) {
         continue;
     }
     $found = true;
     echo '<div class="bline"><a href="' .
         esc_url($o->get_edit_order_url()) .
         '">#' .
         $o->get_id() .
         "</a> " .
         esc_html($state);
     if ($state === "Lokaal" && cfg("export")) {
         form("send", "Doorsturen", $o->get_id());
     }
     echo "</div>";
 }
 if (!$found) {
     echo "<p>Er zijn nog geen openstaande huuraanvragen.</p>";
 }?>
 </section></article></div>
 <?php
}
function toggles($keys)
{
    foreach ($keys as $k) {
        echo '<label class="btog">' .
            esc_html(flags()[$k]) .
            '<input type="checkbox" name="' .
            $k .
            '" ' .
            checked((bool) cfg($k), true, false) .
            "></label>";
    }
}
function activity($s, $n)
{
    echo '<ul data-log="' . $n . '">';
    foreach (array_slice($s["log"] ?: ["Nog geen meldingen."], 0, $n) as $l) {
        echo "<li>" . esc_html($l) . "</li>";
    }
    echo "</ul>";
}
