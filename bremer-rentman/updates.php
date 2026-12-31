<?php
namespace BremerRM;
defined("ABSPATH") || exit();
const FILE_ID = "bremer-rentman/bremer-rentman.php";
const RELEASE_CACHE = "brm_release_cache";
function installed_version()
{
    return get_file_data(__DIR__ . "/bremer-rentman.php", ["v" => "Version"])[
        "v"
    ];
}
function github_json($path)
{
    $res = wp_safe_remote_get("https://api.github.com/repos/" . $path, [
        "timeout" => 10,
        "redirection" => 0,
        "limit_response_size" => 2097152,
        "headers" => ["Accept" => "application/vnd.github+json"],
    ]);
    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        throw new \RuntimeException(
            "GitHub niet bereikbaar of repository niet openbaar. Controleer de naam en probeer later opnieuw.",
        );
    }
    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($data)) {
        throw new \RuntimeException("Ongeldig antwoord van GitHub.");
    }
    return $data;
}
function releases($force = false)
{
    $source = get_option("brm_release_source");
    if (!$source) {
        return [];
    }
    $cached = get_transient(RELEASE_CACHE);
    if (!$force && is_array($cached) && $cached["source"] === $source) {
        return $cached["rows"];
    }
    $list = [];
    $err = "";
    try {
        $repo = $source["name"];
        $info = github_json($repo);
        if (
            ($info["id"] ?? 0) !== $source["id"] ||
            ($info["full_name"] ?? "") !== $repo
        ) {
            throw new \RuntimeException(
                "De identiteit van de repository is gewijzigd. Koppel opnieuw na controle.",
            );
        }
        foreach (github_json($repo . "/releases?per_page=30") as $rel) {
            if (
                !empty($rel["draft"]) ||
                !empty($rel["prerelease"]) ||
                empty($rel["immutable"])
            ) {
                continue;
            }
            $tag = $rel["tag_name"] ?? "";
            if (!preg_match('/^v(\d+\.\d+\.\d+)$/D', $tag, $m)) {
                continue;
            }
            $version = $m[1];
            if (version_compare($version, "1.1.0", "<")) {
                continue;
            }
            $url = "https://github.com/$repo/releases/download/$tag/bremer-rentman.zip";
            foreach ($rel["assets"] ?? [] as $asset) {
                if (
                    ($asset["browser_download_url"] ?? "") !== $url ||
                    !preg_match(
                        '/^sha256:([a-f0-9]{64})$/D',
                        $asset["digest"] ?? "",
                        $hash,
                    )
                ) {
                    continue;
                }
                $list[$version] = [
                    "url" => $url,
                    "hash" => $hash[1],
                    "notes" => sanitize_textarea_field($rel["body"] ?? ""),
                    "link" => "https://github.com/$repo/releases/tag/$tag",
                ];
            }
        }
        uksort($list, fn($a, $b) => version_compare($b, $a));
        if (!$list) {
            $err =
                "Geen geschikte onveranderbare releases gevonden. Controleer de release-instellingen en bestandsnaam.";
        }
    } catch (\Throwable $e) {
        $err = $e->getMessage();
    }
    update_option(
        "brm_release_status",
        ["time" => time(), "error" => $err],
        false,
    );
    set_transient(
        RELEASE_CACHE,
        ["source" => $source, "rows" => $list],
        $err ? 600 : 10800,
    );
    return $list;
}
function offer($version, $row)
{
    return [
        "id" => "https://github.com/#bremer-rentman",
        "slug" => "bremer-rentman",
        "plugin" => FILE_ID,
        "version" => $version,
        "new_version" => $version,
        "package" => $row["url"],
        "url" => $row["link"],
        "requires_php" => "8.1",
        "requires" => "6.5",
    ];
}
add_filter(
    "update_plugins_github.com",
    function ($value, $data, $file) {
        if ($file !== FILE_ID) {
            return $value;
        }
        $rows = releases();
        $v = array_key_first($rows);
        return $v ? offer($v, $rows[$v]) : false;
    },
    10,
    3,
);
add_filter(
    "auto_update_plugin",
    function ($yes, $plugin) {
        if (
            ($plugin->plugin ?? "") === FILE_ID &&
            (get_option("brm_hold_auto") || get_option("brm_run"))
        ) {
            return false;
        }
        return $yes;
    },
    99,
    2,
);
function checked_zip($reply, $url, $upgrader, $extra)
{
    if (($extra["plugin"] ?? "") !== FILE_ID) {
        return $reply;
    }
    if (get_option("brm_run")) {
        return new \WP_Error("brm_busy", "Wacht tot de import is afgerond.");
    }
    $rows = releases(true);
    $target = $GLOBALS["brm_manual_restore"] ?? array_key_first($rows);
    if (
        !$target ||
        !isset($rows[$target]) ||
        $url !== $rows[$target]["url"] ||
        (!isset($GLOBALS["brm_manual_restore"]) &&
            version_compare($target, installed_version(), "<="))
    ) {
        return new \WP_Error(
            "brm_source",
            "Update geweigerd. Controleer de releasebron opnieuw.",
        );
    }
    $tmp = wp_tempnam("bremer-rentman.zip");
    if (!$tmp) {
        return new \WP_Error("brm_temp", "Geen tijdelijke opslag beschikbaar.");
    }
    $res = wp_safe_remote_get($url, [
        "timeout" => 45,
        "stream" => true,
        "filename" => $tmp,
        "limit_response_size" => 16777217,
    ]);
    if (
        is_wp_error($res) ||
        wp_remote_retrieve_response_code($res) !== 200 ||
        filesize($tmp) > 16777216 ||
        !hash_equals($rows[$target]["hash"], (string) hash_file("sha256", $tmp))
    ) {
        wp_delete_file($tmp);
        return new \WP_Error(
            "brm_digest",
            "Download geweigerd. Pakket ontbreekt of de SHA-256-controle is mislukt.",
        );
    }
    if (!class_exists("ZipArchive")) {
        wp_delete_file($tmp);
        return new \WP_Error("brm_zip", "Activeer de PHP-extensie ZipArchive.");
    }
    $z = new \ZipArchive();
    $ok = $z->open($tmp) === true;
    if ($ok) {
        $main = $z->getFromName(FILE_ID, 8192);
        $ok =
            $main &&
            preg_match(
                "/^\s*\*\s*Version:\s*" . preg_quote($target, "/") . '\s*$/m',
                $main,
            ) &&
            $z->locateName("bremer-rentman/updates.php") !== false;
        $bytes = 0;
        for ($i = 0; $ok && $i < $z->numFiles; $i++) {
            $s = $z->statIndex($i);
            $bytes += $s["size"];
            $ok =
                $bytes < 67108864 &&
                str_starts_with($s["name"], "bremer-rentman/") &&
                !str_contains($s["name"], "..") &&
                !str_contains($s["name"], "\\");
        }
        $z->close();
    }
    if (!$ok) {
        wp_delete_file($tmp);
        return new \WP_Error(
            "brm_layout",
            "Pakketnaam, versie of mapstructuur klopt niet.",
        );
    }
    return $tmp;
}
add_filter("upgrader_pre_download", __NAMESPACE__ . "\\checked_zip", 99, 4);
function manage_updates()
{
    if (
        !current_user_can("update_plugins") ||
        !current_user_can("manage_options") ||
        is_multisite()
    ) {
        wp_die("Geen toegang.");
    }
    check_admin_referer("brm_updates");
    $op = sanitize_key($_POST["task"] ?? "");
    try {
        if ($op === "connect") {
            $repo = trim(wp_unslash($_POST["repo"] ?? ""));
            if (
                !preg_match(
                    '~^[a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D',
                    $repo,
                )
            ) {
                throw new \RuntimeException("Gebruik eigenaar/repository.");
            }
            $info = github_json($repo);
            if (
                empty($info["id"]) ||
                strcasecmp($info["full_name"] ?? "", $repo) !== 0 ||
                !empty($info["private"])
            ) {
                throw new \RuntimeException("Ongeldige openbare repository.");
            }
            update_option(
                "brm_release_source",
                ["name" => $info["full_name"], "id" => $info["id"]],
                false,
            );
        } elseif ($op === "disconnect") {
            delete_option("brm_release_source");
            delete_option("brm_release_status");
        } elseif ($op === "resume") {
            delete_option("brm_hold_auto");
        } elseif ($op === "restore") {
            $target = sanitize_text_field($_POST["version"] ?? "");
            $rows = releases(true);
            if (
                !isset($_POST["confirm"], $rows[$target]) ||
                !version_compare($target, installed_version(), "<")
            ) {
                throw new \RuntimeException(
                    "Bevestig een geldige eerdere versie.",
                );
            }
            require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php";
            require_once ABSPATH . "wp-admin/includes/plugin.php";
            require_once ABSPATH . "wp-admin/includes/file.php";
            if (get_filesystem_method() !== "direct") {
                throw new \RuntimeException(
                    "Terugzetten vereist directe schrijfrechten.",
                );
            }
            $GLOBALS["brm_manual_restore"] = $target;
            $filter = function ($u) use ($target, $rows) {
                $u = is_object($u) ? $u : new \stdClass();
                $u->response[FILE_ID] = (object) offer($target, $rows[$target]);
                return $u;
            };
            add_filter("site_transient_update_plugins", $filter, 999);
            update_option("brm_hold_auto", 1, false);
            $skin = new \Automatic_Upgrader_Skin();
            $result = (new \Plugin_Upgrader($skin))->upgrade(FILE_ID);
            remove_filter("site_transient_update_plugins", $filter, 999);
            unset($GLOBALS["brm_manual_restore"]);
            if ($result !== true) {
                throw new \RuntimeException(
                    "Herstel mislukt. Controleer bestanden en back-up.",
                );
            }
            if (
                !is_plugin_active(FILE_ID) &&
                is_wp_error(activate_plugin(FILE_ID, "", false, true))
            ) {
                throw new \RuntimeException("Activeer de plugin handmatig.");
            }
            logline(
                "Teruggezet naar " .
                    $target .
                    ". Automatische updates gepauzeerd.",
            );
        }
        delete_transient(RELEASE_CACHE);
        if (get_option("brm_release_source")) {
            releases(true);
        }
        delete_site_transient("update_plugins");
        wp_update_plugins();
    } catch (\Throwable $e) {
        logline("Updates · " . $e->getMessage());
    }
    wp_safe_redirect(admin_url("admin.php?page=brm#updates"));
    exit();
}
add_action("admin_post_brm_updates", __NAMESPACE__ . "\\manage_updates");
add_action("wp_ajax_brm_check_updates", function () {
    if (!current_user_can("update_plugins") || !current_user_can("manage_options") || is_multisite()) {
        wp_send_json_error([], 403);
    }
    check_ajax_referer("brm_updates", "nonce");
    if (!get_option("brm_release_source")) {
        wp_send_json_error([], 409);
    }
    // Refresh only our plugin, preserving WordPress checks for other extensions.
    $rows = releases(true);
    $latest = array_key_first($rows);
    if ($latest) {
        $cache = get_site_transient("update_plugins");
        if (!is_object($cache)) {
            $cache = new \stdClass();
        }
        unset($cache->response[FILE_ID], $cache->no_update[FILE_ID]);
        $bucket = version_compare($latest, installed_version(), ">") ? "response" : "no_update";
        $cache->{$bucket}[FILE_ID] = (object) offer($latest, $rows[$latest]);
        set_site_transient("update_plugins", $cache);
    }
    ob_start();
    updates_panel();
    wp_send_json_success(["panel" => ob_get_clean()]);
});
function updates_panel()
{
    if (!current_user_can("update_plugins") || is_multisite()) {
        return;
    }
    $src = get_option("brm_release_source");
    $rows = releases();
    $status = get_option("brm_release_status");
    $current = installed_version();
    $latest = array_key_first($rows);
    echo '<section style="border-left:4px solid #c41822;padding:14px 20px;background:white;margin:14px 0"><h2>Pluginupdates · ' .
        esc_html($current) .
        "</h2>";
    if (!class_exists("ZipArchive")) {
        echo "<p>Voor updates moet de host PHP ZipArchive inschakelen.</p>";
    }
    echo '<form method="post" action="' .
        esc_url(admin_url("admin-post.php")) .
        '"><input type="hidden" name="action" value="brm_updates">';
    wp_nonce_field("brm_updates");
    if (!$src) {
        echo '<p>Koppel alleen een eigen vertrouwde openbare GitHub-repository met onveranderbare releases. Wie daar publiceert kan code op deze website uitvoeren.</p><input required name="repo" placeholder="eigenaar/repository"> <button class="button" name="task" value="connect">Koppelen</button>';
    } else {
        echo '<p class="brm-result" role="status">' .
            esc_html(
                $src["name"] .
                    " · Laatste controle " .
                    wp_date("d-m-Y H:i", $status["time"] ?? time()) .
                    " · " .
                    ($status["error"] ?:
                        ($latest && version_compare($latest, $current, ">")
                            ? "Versie " . $latest . " beschikbaar"
                            : "Bijgewerkt")),
            ) .
            "</p>";
        echo '<button class="button" name="task" value="check">Controleer op updates</button> ';
        if ($latest && version_compare($latest, $current, ">")) {
            echo '<a class="button button-primary" href="' .
                esc_url(
                    wp_nonce_url(
                        admin_url(
                            "update.php?action=upgrade-plugin&plugin=" .
                                urlencode(FILE_ID),
                        ),
                        "upgrade-plugin_" . FILE_ID,
                    ),
                ) .
                '">Nu bijwerken</a> ';
        }
        if (get_option("brm_hold_auto")) {
            echo '<button class="button" name="task" value="resume">Pauze automatische updates opheffen</button> ';
        }
        echo '<button class="button" name="task" value="disconnect">Ontkoppelen</button><details><summary>Wijzigingen per versie</summary>';
        foreach ($rows as $v => $row) {
            echo '<p><a href="' .
                esc_url($row["link"]) .
                '">' .
                esc_html($v) .
                "</a><br>" .
                nl2br(esc_html($row["notes"])) .
                "</p>";
        }
        echo "</details>";
        $old = array_filter(
            array_keys($rows),
            fn($v) => version_compare($v, $current, "<"),
        );
        if ($old) {
            echo '<details><summary>Eerdere versie herstellen</summary><p>Alleen pluginbestanden worden teruggezet. Automatische updates worden gepauzeerd.</p><select name="version">';
            foreach ($old as $v) {
                echo "<option>" . esc_html($v) . "</option>";
            }
            echo '</select> <label><input type="checkbox" name="confirm"> Ik heb een back-up en wil terugzetten</label> <button class="button" name="task" value="restore">Terugzetten</button></details>';
        }
    }
    echo "</form></section>";
}
