<?php
/**
 * hooks.php
 * WHMCS auto-loads any file named hooks.php inside an active addon
 * module's folder. This registers:
 *   1. A client-area nav tab pointing at the forum
 *   2. A "Recent Forum Activity" dashboard widget
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use ClientForum\Forum;

require_once __DIR__ . '/lib/Forum.php';

add_hook('ClientAreaPrimaryNavbar', 1, function ($primaryNavbar) {
    $primaryNavbar->addChild('Forum', [
        'label' => 'Forum',
        'uri' => 'index.php?m=clientforum',
        'order' => 60,
    ]);
});

add_hook('ClientAreaHeadOutput', 1, function ($vars) {
    // filemtime makes the URL change with every update, so browsers never use an old copy.
    $ver = @filemtime(__DIR__ . '/css/forum.css') ?: '0';
    // Path from the WHMCS folder, so the files also load on friendly URLs
    // like /knowledgebase/12/Title.html (a relative path 404s there).
    $webRoot = isset($vars['WEB_ROOT']) ? rtrim((string) $vars['WEB_ROOT'], '/') : '';
    if ($webRoot === '') {
        $systemUrl = (string) \WHMCS\Config\Setting::getValue('SystemURL');
        $webRoot = rtrim((string) parse_url($systemUrl, PHP_URL_PATH), '/');
    }
    $base = htmlspecialchars($webRoot, ENT_QUOTES) . '/modules/addons/clientforum/';
    return '<link rel="stylesheet" type="text/css" href="' . $base . 'css/forum.css?v=' . $ver . '">'
        . (($_GET['m'] ?? '') === 'clientforum' ? '<script src="' . $base . 'js/forum.js?v=' . $ver . '"></script>' : '');
});

/** "Recent Forum Activity" box on the client area home page. */
add_hook('ClientAreaHomepagePanels', 1, function ($panels) {
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    $recent = $clientId ? Forum::getRecentActivity($clientId, 5) : [];
    if (count($recent) === 0) {
        return;
    }
    $panel = $panels->addChild('clientforum-recent', [
        'label' => 'Recent Forum Activity',
        'icon' => 'fa-comments',
        'order' => 250,
        'extras' => ['color' => 'blue', 'btn-link' => 'index.php?m=clientforum', 'btn-text' => 'View Forum', 'btn-icon' => 'fa-arrow-right'],
    ]);
    foreach ($recent as $i => $thread) {
        $panel->addChild('clientforum-thread-' . (int) $thread->id, [
            'label' => htmlspecialchars(html_entity_decode($thread->title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'),
            'uri' => 'index.php?m=clientforum&forumaction=thread&thread_id=' . (int) $thread->id,
            'order' => ($i + 1) * 10,
        ]);
    }
});
