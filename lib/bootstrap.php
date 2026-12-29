<?php
/**
 * Forma – Common requires for admin / API / front controller.
 */
require_once ROOT_DIR . '/config.php';
require_once ROOT_DIR . '/lib/Database.php';
require_once ROOT_DIR . '/lib/Auth.php';
require_once ROOT_DIR . '/lib/PageRepo.php';
require_once ROOT_DIR . '/lib/BlogRepo.php';
require_once ROOT_DIR . '/lib/SnippetRepo.php';
require_once ROOT_DIR . '/lib/PodcastRepo.php';
require_once ROOT_DIR . '/lib/MediaRepo.php';
require_once ROOT_DIR . '/lib/Search.php';
require_once ROOT_DIR . '/lib/Feed.php';
require_once ROOT_DIR . '/lib/Render.php';
require_once ROOT_DIR . '/lib/AgentOAuth.php';
require_once ROOT_DIR . '/lib/Agent.php';
require_once ROOT_DIR . '/lib/WireBody.php';
require_once ROOT_DIR . '/lib/AgentCheckpoint.php';
require_once ROOT_DIR . '/lib/AgentOpenApi.php';
require_once ROOT_DIR . '/lib/AgentMcp.php';
require_once ROOT_DIR . '/lib/License.php';
require_once ROOT_DIR . '/lib/Htaccess.php';
require_once ROOT_DIR . '/lib/StaticFallback.php';
require_once ROOT_DIR . '/lib/HostingCheck.php';
require_once ROOT_DIR . '/lib/Seo.php';
require_once ROOT_DIR . '/lib/RedirectRepo.php';
require_once ROOT_DIR . '/lib/Importer.php';
require_once ROOT_DIR . '/lib/SitePackage.php';
require_once ROOT_DIR . '/lib/Updater.php';
require_once ROOT_DIR . '/lib/SiteIdentity.php';
require_once ROOT_DIR . '/lib/Analytics.php';

try {
    SiteIdentity::sendHeaders();
    SiteIdentity::logOnce();
} catch (Throwable $e) {
    error_log('Forma identity check failed: ' . $e->getMessage());
}
