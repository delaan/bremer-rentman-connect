<?php
namespace BremerRM;
defined("ABSPATH") || exit();
function start()
{
    $r = [
        "id" => wp_generate_uuid4(),
        "stage" => cfg("cats") ? "folders" : "equipment",
        "count" => 0,
        "errors" => 0,
        "seq" => 0,
        "url" => "",
    ];
    if (!add_option("brm_run", $r, "", false)) {
        return;
    }
    update_option("brm_last", time(), false);
    logline("Import gestart.");
    queue($r);
}
function queue($r, $delay = 1)
{
    if (
        !as_schedule_single_action(
            time() + $delay,
            "brm_step",
            [$r["id"], $r["seq"]],
            "brm",
        )
    ) {
        delete_option("brm_run");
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
    $r = get_option("brm_run");
    if (($r["id"] ?? "") !== $id || $r["seq"] != $seq) {
        return;
    }
    if (!active()) {
        delete_option("brm_run");
        return;
    }
    try {
        $stage = $r["stage"];
        if ($stage === "files") {
            $pid = array_shift($r["pending"]);
            try {
                photos($pid);
            } catch (\Throwable $e) {
                if ($e->getCode() == 429) {
                    throw $e;
                }
                $r["errors"]++;
                logline("Foto product " . $pid . " · " . $e->getMessage());
            }
            if (!$r["pending"]) {
                $r["stage"] = "equipment";
            }
        } else {
            $res = api(
                $r["url"] ?:
                "/" . $stage . "?limit=" . ($stage === "folders" ? 100 : 10),
            );
            $r["url"] = $res["next_page_url"] ?? "";
            if ($stage === "folders") {
                $folders = $r["seq"] ? get_option("brm_folders", []) : [];
                foreach ($res["data"] as $f) {
                    $folders[$f["id"]] = [$f["name"], linkid($f["parent"])];
                }
                update_option("brm_folders", $folders, false);
                if (!$r["url"]) {
                    $r["stage"] = "equipment";
                }
            } else {
                $r["pending"] = [];
                foreach ($res["data"] as $a) {
                    try {
                        $pid = product($a, $id);
                        if ($pid) {
                            $r["count"]++;
                            if (cfg("media") || cfg("relations")) {
                                $r["pending"][] = $pid;
                            }
                        }
                    } catch (\Throwable $e) {
                        $r["errors"]++;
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
        if ($stage !== "folders" && $r["stage"] === "equipment" && !$r["url"]) {
            delete_option("brm_run");
            logline(
                "Klaar · " .
                    $r["count"] .
                    " producten · " .
                    $r["errors"] .
                    " fouten.",
            );
            return;
        }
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
            delete_option("brm_run");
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
function product($a, $run)
{
    $id = absint($a["id"] ?? 0);
    if (!$id || !isset($a["in_shop"], $a["in_archive"], $a["rental_sales"])) {
        throw new \Exception("Ontbrekende materiaalvelden.");
    }
    $pid = lookup($id);
    $new = !$pid;
    if (
        $a["in_archive"] ||
        !empty($a["temporary"]) ||
        $a["rental_sales"] !== "Rental" ||
        !$a["in_shop"]
    ) {
        if ($pid && get_post_status($pid) === "publish") {
            wp_update_post(["ID" => $pid, "post_status" => "draft"]);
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
    $w->set_manage_stock(false);
    return $w->save();
}
function photos($pid)
{
    $w = wc_get_product($pid);
    if (!$w) {
        return;
    }
    $base = "/equipment/" . absint($w->get_meta("_brm_id")) . "/";
    if (cfg("relations")) {
        foreach (["accessories", "equipmentsetscontent"] as $key) {
            $list = [];
            if ($key === "accessories" || $w->get_meta("_brm_is_combination")) {
                foreach (rows($base . $key) as $row) {
                    $list[linkid($row["equipment"])] = absint($row["quantity"]);
                };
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
    if ($images || $w->get_meta("_brm_auto_photo")) {
        $w->set_image_id(array_shift($images) ?: 0);
        $w->set_gallery_image_ids($images);
        $w->update_meta_data("_brm_auto_photo", 1);
        $w->save();
    }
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
        };
    }
});
