<?php
namespace BremerRM;
defined("ABSPATH") || exit();
function finish_run($r, $state)
{
    if (!$r || ($r["id"] ?? "") !== (get_option("brm_run")["id"] ?? null)) {
        return;
    }
    $r["state"] = $state;
    $r["ended"] = time();
    unset($r["buffer"], $r["stamps"], $r["focus"], $r["public_ids"], $r["url"], $r["pending"], $r["flags"], $r["targets"], $r["approval"]);
    update_option("brm_summary", $r, false);
    delete_option("brm_run");
}
function eligible($a)
{
    return empty($a["in_archive"]) &&
        empty($a["temporary"]) &&
        ($a["rental_sales"] ?? "") === "Rental" &&
        (cfg("all") || !empty($a["in_shop"]));
}
// A stamp is committed only after all enabled detail requests have succeeded.
function stamp($a, $pid, $profile)
{
    $locks = [];
    foreach (["title","text","price","cats","media"] as $field) {
        $locks[] = (bool) get_post_meta($pid, "_brm_lock_" . $field, true);
    }
    $a = array_intersect_key($a, array_flip([
        "id","modified","in_shop","in_archive","temporary","rental_sales","name","code",
        "price","folder","image","shop_description_long","shop_description_short",
        "shop_featured","shop_seo_title","shop_seo_keyword","shop_seo_description",
        "current_quantity","height","width","length","weight","power","custom","is_combination",
    ]));
    ksort($a);
    return hash("sha256", serialize([$profile, $a, $locks, get_post_status($pid)]));
}
function sync_profile()
{
    $config = get_option("brm_config", []);
    unset($config["interval"], $config["page"]);
    return hash("sha256", serialize([$config, cfg("cats") ? get_option("brm_folders", []) : []]));
}
function quick_page(&$r)
{
    $page = api($r["url"] ?: "/equipment?limit=100");
    $rows = $page["data"];
    $r["url"] = $page["next_page_url"] ?? "";
    $r["scanned"] += count($rows);
    $map = [];
    if ($rows && array_column($rows,"id")) {
        $posts = get_posts([
            "post_type"=>"product", "post_status"=>["publish","private","draft","pending","future"],
            "numberposts"=>-1, "meta_key"=>"_brm_id", "meta_compare"=>"IN",
            "meta_value"=>array_column($rows,"id"), "no_found_rows"=>true,
        ]);
        foreach ($posts as $post) {
            $map[(int)get_post_meta($post->ID,"_brm_id",true)] = $post->ID;
        }
    }
    foreach ($rows as $a) {
        if (cfg("strict")) shop_flag($a);
        if (empty($a["id"]) || !isset($a["in_shop"], $a["in_archive"], $a["rental_sales"])) {
            throw new \RuntimeException("Onvolledige Rentman-gegevens.", 403);
        }
        $pid = $map[$a["id"] ?? 0] ?? 0;
        if (!eligible($a)) {
            if (!$pid || get_post_status($pid) !== "publish") continue;
        } else {
            $r["total"]++;
            if ($pid && stamp($a,$pid,$r["profile"]) === get_post_meta($pid,"_brm_stamp",true)) {
                $r["same"]++;
                $r["count"]++;
                continue;
            }
        }
        $r["buffer"][] = $a;
    }
}
function start($mode = "sync", $approval = "", $future = false, $full = false)
{
    $quick = $mode === "sync" && !$full;
    $r = [
        "quick" => $quick, "buffer" => [], "same" => 0, "hidden" => 0,
        "id" => wp_generate_uuid4(),
        "stage" => $mode === "sync" ? ($quick ? (cfg("cats") ? "folders" : "equipment") : "counting") : "review",
        "mode" => $mode,
        "approval" => $approval,
        "future" => $future,
        "started" => time(),
        "changed" => time(),
        "total" => 0,
        "scanned" => 0,
        "new" => 0,
        "existing" => 0,
        "photos" => 0,
        "conflicts" => 0,
        "failed" => 0,
        "count" => 0,
        "errors" => 0,
        "seq" => 0,
        "url" => "",
    ];
    if (!add_option("brm_run", $r, "", false)) {
        return;
    }
    if ($mode !== "apply") {
        delete_option("brm_plan");
    }
    if ($mode !== "sync") {
        logline("Webshopcontrole gestart.");
        queue($r);
        return;
    }
    update_option("brm_last", time(), false);
    logline($quick ? "Snelle synchronisatie gestart." : "Volledige synchronisatie gestart.");
    queue($r);
}
function queue($r, $delay = 0)
{
    if (
        !as_schedule_single_action(
            time() + $delay,
            "brm_step",
            [$r["id"], $r["seq"]],
            "brm",
        )
    ) {
        finish_run($r, "failed");
        logline("Wachtrij niet beschikbaar.");
    }
}
function rows($url)
{
    do {
        $res = api($url);
        yield from $res["data"];
        $url = $res["next_page_url"] ?? null;
    } while ($url);
}
function step($id, $seq)
{
    $lock = "brm_worker";
    if ((int) get_option($lock, 0) < time() - 900 && get_option($lock)) {
        delete_option($lock);
    }
    if (!add_option($lock, time(), " ", false)) {
        if ((get_option("brm_run")["id"] ?? "") === $id) {
            as_schedule_single_action(
                time() + 30,
                "brm_step",
                [$id, $seq],
                "brm",
            );
        }
        return;
    }
    try {
        process_step($id, $seq);
    } finally {
        delete_option($lock);
    }
}
function process_step($id, $seq)
{
    $r = get_option("brm_run");
    if (($r["id"] ?? "") !== $id || $r["seq"] != $seq) {
        return;
    }
    if (!active()) {
        finish_run($r, "failed");
        return;
    }
    try {
        $r += [
            "started" => get_option("brm_last", time()),
            "changed" => time(),
            "photos" => 0,
            "existing" => 0,
            "new" => 0,
            "failed" => 0,
            "conflicts" => 0,
        ];
        $stage = $r["stage"];
        $r += ["quick"=>false, "buffer"=>[], "same"=>0, "hidden"=>0];
        if ($stage === "review") {
            clean_step($r);
        } elseif ($stage === "trash") {
            trash_step($r);
        } elseif ($stage === "counting") {
            // Include published items that may need to return to draft.
            if (!$r["scanned"] && cfg("strict")) {
                $published = get_posts([
                    "post_type" => "product", "post_status" => "publish",
                    "meta_key" => "_brm_id", "fields" => "ids",
                    "numberposts" => 11, "no_found_rows" => true,
                ]);
                if (count($published) <= 10) {
                    $r["focus"] = [];
                    foreach ($published as $pid) {
                        $rid = (int) get_post_meta($pid, "_brm_id", true);
                        $r["public_ids"][$rid] = true;
                    }
                }
            }
            $res = api($r["url"] ?: "/equipment?limit=100");
            $r["scanned"] += count($res["data"]);
            foreach ($res["data"] as $a) {
                $selected = eligible($a);
                if ($selected) $r["total"]++;
                if (isset($r["focus"])) {
                    $rid = (int) ($a["id"] ?? 0);
                    if (!$rid) {
                        unset($r["buffer"], $r["stamps"], $r["focus"]);
                    } elseif ($selected || isset($r["public_ids"][$rid])) {
                        $r["focus"][$rid] = $rid;
                        if (count($r["focus"]) > 10) unset($r["buffer"], $r["stamps"], $r["focus"]);
                    }
                }
            }
            $r["url"] = $res["next_page_url"] ?? "";
            if (!$r["url"]) {
                $r["stage"] = cfg("cats") ? "folders" : "equipment";
                logline($r["total"] . " artikelen geselecteerd.");
            }
        } elseif ($stage === "files") {
            $pid = array_shift($r["pending"]);
            try {
                $r["photos"] += (int) photos($pid);
                if (isset($r["stamps"][$pid])) {
                    update_post_meta($pid, "_brm_stamp", $r["stamps"][$pid]);
                }
            } catch (\Throwable $e) {
                if ($e->getCode() == 429) {
                    throw $e;
                }
                $r["errors"]++;
                logline("Foto product " . $pid . " · " . $e->getMessage());
            }
            unset($r["stamps"][$pid]);
            if (!$r["pending"]) {
                $r["stage"] = "equipment";
            }
        } else {
            if ($stage === "equipment") $r["profile"] ??= sync_profile();
            if ($stage === "equipment" && $r["quick"]) {
                if (!$r["buffer"]) quick_page($r);
                $res = ["data"=>array_splice($r["buffer"],0,10), "next_page_url"=>$r["url"]];
            } elseif ($stage === "equipment" && isset($r["focus"])) {
                $res = ["data" => []];
                if ($r["focus"]) {
                    $rid = array_shift($r["focus"]);
                    $item = api("/equipment/" . $rid)["data"];
                    if (($item["id"] ?? null) !== $rid) {
                        throw new \RuntimeException("Onverwacht antwoord voor materiaal #" . $rid);
                    }
                    $res["data"][] = $item;
                }
            } else {
                $res = api($r["url"] ?: "/" . $stage . "?limit=" . ($stage === "folders" ? 100 : 10));
            }
            $r["url"] = $res["next_page_url"] ?? "";
            if ($stage === "folders") {
                $folders = !empty($r["folder_count"])
                    ? get_option("brm_folders", [])
                    : [];
                foreach ($res["data"] as $f) {
                    $folders[$f["id"]] = [$f["name"], linkid($f["parent"])];
                }
                $r["folder_count"] = count($folders);
                update_option("brm_folders", $folders, false);
                if (!$r["url"]) {
                    $r["stage"] = "equipment";
                    logline("Categorieën opgehaald.");
                }
            } else {
                $r["compared"] = ($r["compared"] ?? 0) + count($res["data"]);
                $r["pending"] = [];
                foreach ($res["data"] as $a) {
                    try {
                        $wasNew = false;
                        $hidden = false;
                        $pid = product($a, $id, $wasNew, $hidden);
                        if ($hidden) $r["hidden"]++;
                        if ($pid) {
                            $r["count"]++;
                            $r[$wasNew ? "new" : "existing"]++;
                            if (cfg("media") || cfg("relations")) {
                                $r["pending"][] = $pid;
                                $r["stamps"][$pid] = stamp($a,$pid,$r["profile"]);
                            } else {
                                update_post_meta($pid,"_brm_stamp",stamp($a,$pid,$r["profile"]));
                            }
                        }
                    } catch (\Throwable $e) {
                        if ($e->getCode() === 409) {
                            $r["conflicts"]++;
                        } else {
                            $r["errors"]++;
                            $r["failed"]++;
                        }
                        logline(
                            "Materiaal " .
                                absint($a["id"] ?? 0) .
                                " · " .
                                $e->getMessage(),
                        );
                    }
                }
                if ($r["pending"]) {
                    $r["stage"] = "files";
                }
            }
        }
        if ((get_option("brm_run")["id"] ?? "") !== $id) {
            return;
        }
        if (
            in_array($stage, ["files", "equipment"], true) &&
            $r["stage"] === "equipment" &&
            !$r["url"] && empty($r["focus"]) && !$r["buffer"]
        ) {
            if (
                cfg("strict") &&
                get_option("brm_auto_clean") &&
                !$r["errors"] &&
                !$r["conflicts"] &&
                $r["count"] === $r["total"]
            ) {
                $r["stage"] = "review";
                $r["mode"] = "auto";
                $r["scanned"] = 0;
                $r["seq"]++;
                $r["changed"] = time();
                update_option("brm_run", $r, false);
                queue($r);
                return;
            }
            finish_run($r, "done");
            logline(
                "Klaar · " .
                    $r["count"] .
                    " gecontroleerd · " . $r["same"] . " ongewijzigd · " . $r["hidden"] . " offline · " .
                    $r["errors"] .
                    " fouten.",
            );
            return;
        }
        $r["changed"] = time();
        $r["seq"]++;
        $r["retry"] = 0;
        update_option("brm_run", $r, false);
        queue($r);
    } catch (\Throwable $e) {
        $r = get_option("brm_run");
        if (($r["id"] ?? "") !== $id) {
            return;
        }
        logline($e->getMessage());
        $r["retry"] = 1 + ($r["retry"] ?? 0);
        if ($r["retry"] <= 3 && !in_array($e->getCode(), [401, 403])) {
            update_option("brm_run", $r, false);
            queue($r, 60 * $r["retry"]);
        } else {
            finish_run($r, "failed");
            logline("Import afgebroken.");
        }
    }
}
function lookup($id)
{
    $ids = get_posts([
        "post_type" => "product",
        "post_status" => ["publish", "private", "draft", "pending", "future"],
        "meta_key" => "_brm_id",
        "meta_value" => $id,
        "numberposts" => 1,
        "fields" => "ids",
    ]);
    return $ids[0] ?? 0;
}
function category($id, $seen = [])
{
    $f = get_option("brm_folders", [])[$id] ?? null;
    if (!$f || isset($seen[$id])) {
        return 0;
    }
    $seen[$id] = 1;
    $parent = category($f[1], $seen);
    $name = sanitize_text_field($f[0]);
    $t =
        term_exists($name, "product_cat", $parent) ?:
        wp_insert_term($name, "product_cat", ["parent" => $parent]);
    return is_wp_error($t) ? 0 : (int) $t["term_id"];
}
function product($a, $run, &$wasNew = null, &$hidden = null)
{
    $id = absint($a["id"] ?? 0);
    if (!$id || !isset($a["in_shop"], $a["in_archive"], $a["rental_sales"])) {
        throw new \Exception("Ontbrekende materiaalvelden.");
    }
    if (cfg("strict")) {
        shop_flag($a);
    }
    $restore = false;
    $pid = lookup($id);
    if (!$pid && eligible($a)) {
        $trash = get_posts([
            "post_type" => "product",
            "post_status" => "trash",
            "meta_key" => "_brm_id",
            "meta_value" => $id,
            "numberposts" => 1,
            "fields" => "ids",
        ]);
        if (
            $trash &&
            cfg("strict") &&
            (int) get_post_meta($trash[0], "_brm_removed", true) === $id
        ) {
            $pid = $trash[0];
            $restore = true;
        } elseif ($trash) {
            throw new \RuntimeException(
                "Product #" .
                    $trash[0] .
                    " staat in de prullenbak. Overgeslagen.",
                409,
            );
        }
    }
    $new = !$pid;
    $wasNew = $new;
    if (eligible($a)) {
        $sku = sanitize_text_field($a["code"] ?? "");
        $other = $sku ? wc_get_product_id_by_sku($sku) : 0;
        if ($other && (int) $other !== (int) $pid) {
            throw new \RuntimeException(
                "Artikelnummer " .
                    $sku .
                    " al in gebruik bij WooCommerce #" .
                    $other .
                    ". Overgeslagen.",
                409,
            );
        }
        if (
            $pid &&
            get_post_meta($pid, "_brm_seen", true) === $run &&
            $run === (get_option("brm_run")["id"] ?? null)
        ) {
            return 0;
        }
    }
    if (
        $a["in_archive"] ||
        !empty($a["temporary"]) ||
        $a["rental_sales"] !== "Rental" ||
        !$a["in_shop"]
    ) {
        if ($pid && get_post_status($pid) === "publish") {
            if (!wp_update_post(["ID" => $pid, "post_status" => "draft"])) {
                throw new \RuntimeException("Op concept zetten mislukt.");
            }
            $hidden = true;
            delete_post_meta($pid, "_brm_stamp");
        }
        if (
            !cfg("all") ||
            $a["in_archive"] ||
            !empty($a["temporary"]) ||
            $a["rental_sales"] !== "Rental"
        ) {
            return 0;
        }
    }
    if ($restore) {
        if (!wp_untrash_post($pid)) {
            throw new \Exception("Herstel mislukt voor #" . $pid);
        }
        delete_post_meta($pid, "_brm_removed");
    }
    $w = $new ? new \WC_Product_Simple() : wc_get_product($pid);
    if (!$w) {
        throw new \Exception("Product ontbreekt.");
    }
    if ($new) {
        $w->set_status(
            cfg("publish") && isset($a["price"]) && $a["in_shop"]
                ? "publish"
                : "draft",
        );
    }
    foreach (["title", "text", "price", "cats", "media"] as $k) {
        $sync[$k] = $new || (cfg($k) && !$w->get_meta("_brm_lock_" . $k));
    }
    if ($sync["title"]) {
        $w->set_name(sanitize_text_field($a["name"]));
    }
    if ($sync["text"]) {
        $w->set_description(wp_kses_post($a["shop_description_long"] ?? ""));
        $w->set_short_description(
            wp_kses_post($a["shop_description_short"] ?? ""),
        );
    }
    if ($sync["price"] && isset($a["price"]) && is_numeric($a["price"])) {
        $w->set_regular_price($a["price"]);
        $w->set_price($a["price"]);
    }
    if (
        $sync["cats"] &&
        cfg("cats") &&
        ($cat = category(linkid($a["folder"] ?? 0)))
    ) {
        $w->set_category_ids([$cat]);
    }
    $code = sanitize_text_field($a["code"] ?? "");
    if ($code && $code !== $w->get_sku() && !wc_get_product_id_by_sku($code)) {
        $w->set_sku($code);
    }
    $w->update_meta_data("_brm_id", $id);
    $w->update_meta_data("_brm_seen", $run);
    $w->update_meta_data("_brm_cover", linkid($a["image"] ?? 0));
    foreach (
        [
            "code",
            "current_quantity",
            "height",
            "width",
            "length",
            "weight",
            "power",
            "custom",
            "is_combination",
        ]
        as $key
    ) {
        if (array_key_exists($key, $a)) {
            $w->update_meta_data("_brm_" . $key, $a[$key]);
        }
    }
    if (
        cfg("strict") &&
        cfg("publish") &&
        $a["in_shop"] &&
        $w->get_status() === "draft" &&
        isset($a["price"]) &&
        is_numeric($w->get_price())
    ) {
        $w->set_status("publish");
    }
    if (cfg("featured") && is_bool($a["shop_featured"] ?? null)) {
        $w->set_featured($a["shop_featured"]);
    }
    if (cfg("seo")) {
        foreach (
            [
                "shop_seo_title" => "title",
                "shop_seo_keyword" => "focuskw",
                "shop_seo_description" => "metadesc",
            ]
            as $field => $meta
        ) {
            $value = sanitize_text_field($a[$field] ?? "");
            if ($value !== "") {
                $w->update_meta_data("_yoast_wpseo_" . $meta, $value);
            }
        };
    }
    $w->set_manage_stock(false);
    if ($pid) delete_post_meta($pid, "_brm_stamp");
    $saved = $w->save();
    if (!$saved) throw new \RuntimeException("Opslaan mislukt.");
    if ($a["in_shop"] && get_post_status($saved) === "draft") {
        $why = !cfg("publish") ? "direct publiceren staat uit" :
            (!cfg("strict") && !$new ? "exclusieve webshopselectie staat uit" :
            (!isset($a["price"]) || !is_numeric($w->get_price()) ? "prijs ontbreekt" : "controleer de productstatus"));
        logline("Product #" . $saved . " blijft concept · " . $why . ".");
    }
    return $saved;
}
function photos($pid)
{
    $w = wc_get_product($pid);
    if (!$w) {
        throw new \RuntimeException("Product ontbreekt tijdens detailcontrole.");
    }
    $base = "/equipment/" . absint($w->get_meta("_brm_id")) . "/";
    if (cfg("relations")) {
        foreach (["accessories", "equipmentsetscontent"] as $key) {
            $list = [];
            if ($key === "accessories" || $w->get_meta("_brm_is_combination")) {
                foreach (rows($base . $key) as $row) {
                    $list[linkid($row["equipment"])] = absint($row["quantity"]);
                }
            }
            update_post_meta($pid, "_brm_" . $key, $list);
        }
    }
    if (!cfg("media") || $w->get_meta("_brm_lock_media")) {
        return;
    }
    require_once ABSPATH . "wp-admin/includes/file.php";
    require_once ABSPATH . "wp-admin/includes/media.php";
    require_once ABSPATH . "wp-admin/includes/image.php";
    $images = [];
    $cover = (int) $w->get_meta("_brm_cover");
    foreach (rows($base . "files") as $f) {
        if (
            empty($f["in_webshop"]) ||
            ($f["classified"] ?? true) ||
            empty($f["url"])
        ) {
            continue;
        }
        $ext = strtolower(ltrim($f["extension"] ?? "", "."));
        if (!in_array($ext, ["jpg", "jpeg", "png", "gif", "webp"], true)) {
            continue;
        }
        $fid = absint($f["id"]);
        $key = $fid . "-" . md5($f["modified"] ?? "");
        $found = get_posts([
            "post_type" => "attachment",
            "post_status" => "inherit",
            "fields" => "ids",
            "meta_key" => "_brm_file",
            "meta_value" => $key,
            "numberposts" => 1,
        ]);
        $aid = $found[0] ?? 0;
        if (!$aid) {
            $tmp = wp_tempnam();
            try {
                if (!str_starts_with($f["url"], "https://")) {
                    throw new \Exception("Geen HTTPS-afbeelding.");
                }
                $res = wp_safe_remote_get($f["url"], [
                    "timeout" => 15,
                    "stream" => true,
                    "filename" => $tmp,
                    "limit_response_size" => 12582913,
                ]);
                if (
                    is_wp_error($res) ||
                    wp_remote_retrieve_response_code($res) !== 200 ||
                    filesize($tmp) > 12582912 ||
                    !wp_get_image_mime($tmp)
                ) {
                    throw new \Exception(
                        "Afbeelding niet leesbaar of groter dan 12 MB.",
                    );
                }
                $aid = media_handle_sideload(
                    [
                        "name" =>
                            sanitize_title($w->get_name()) .
                            "-" .
                            $fid .
                            "." .
                            $ext,
                        "tmp_name" => $tmp,
                    ],
                    $pid,
                );
                if (is_wp_error($aid)) {
                    throw new \Exception("Media-import mislukt.");
                }
                update_post_meta($aid, "_brm_file", $key);
                update_post_meta(
                    $aid,
                    "_wp_attachment_image_alt",
                    $w->get_name(),
                );
            } finally {
                if ($tmp && file_exists($tmp)) {
                    unlink($tmp);
                }
            }
        }
        if ($fid === $cover) {
            array_unshift($images, $aid);
        } else {
            $images[] = $aid;
        }
    }
    $n = count($images);
    if ($images || $w->get_meta("_brm_auto_photo")) {
        $w->set_image_id(array_shift($images) ?: 0);
        $w->set_gallery_image_ids($images);
        $w->update_meta_data("_brm_auto_photo", 1);
        $w->save();
    }
    return $n;
}
add_action("woocommerce_product_options_general_product_data", function () {
    global $post;
    if (!get_post_meta($post->ID, "_brm_id", true)) {
        return;
    }
    echo "<p>Rentman #" .
        absint(get_post_meta($post->ID, "_brm_id", true)) .
        " · Totale voorraad " .
        esc_html(get_post_meta($post->ID, "_brm_current_quantity", true)) .
        "</p>";
    foreach (["title", "text", "price", "cats", "media"] as $k) {
        woocommerce_wp_checkbox([
            "id" => "_brm_lock_" . $k,
            "label" => "Blokkeer · " . flags()[$k],
        ]);
    }
});
add_action("woocommerce_admin_process_product_object", function ($w) {
    if ($w->get_meta("_brm_id") && isset($_POST["_regular_price"])) {
        foreach (["title", "text", "price", "cats", "media"] as $k) {
            $w->update_meta_data(
                "_brm_lock_" . $k,
                isset($_POST["_brm_lock_" . $k]) ? "yes" : "",
            );
        }
    }
});
