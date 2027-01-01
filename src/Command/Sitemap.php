<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MwCli\Command;
use MwCli\Runner;

/**
 * Generates sitemaps for search engines.
 */
class Sitemap extends Command
{
    /**
     * Writes the sitemap files and their index.
     *
     * Runs MediaWiki's generateSitemap.php. It writes the sitemap files and an index of them,
     * sitemap-index-<wiki ID>.xml, which search engines are pointed to, e.g. by a Sitemap line in
     * robots.txt.
     *
     * Unless $wgSitemapNamespaces lists the namespaces, the sitemap has those with pages that
     * $wgNamespaceRobotPolicies, or else $wgDefaultRobotPolicy, lets search engines index. Either
     * way, only namespaces that anonymous users can read, as the files are served to anyone; read
     * restrictions on single pages aren't checked. Redirects and pages with __NOINDEX__ are left
     * out. The files of an earlier run in the directory are replaced.
     *
     * ## OPTIONS
     *
     * [--dir=<dir>]
     * : Directory to write to. Default: sitemap in the wiki's directory.
     *
     * [--url-path=<path>]
     * : URL path at which the web server serves the directory, e.g. /sitemap/. Needed with --dir.
     * Default: sitemap under $wgScriptPath.
     *
     * [--compress]
     * : Compress the sitemap files with gzip.
     *
     * ## EXAMPLES
     *
     *     mw sitemap generate
     *     mw sitemap generate --dir=/var/www/html/sitemap --url-path=/sitemap/ --compress
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function generate(array $args, array $assocArgs): void
    {
        $config = $this->services()->getMainConfig();
        $dir = $assocArgs['dir'] ?? null;
        $url = $assocArgs['url-path'] ?? null;
        // The index lists the files by URL, which mw can't guess for another directory.
        $dir !== null && $url === null
            && Runner::error('--dir needs --url-path, the URL path of the directory.');
        $dir = $dir === null
            ? $this->cli->wikiPath() . '/sitemap'
            : $this->cli->absolutePath((string) $dir);
        $url = (string) ($url ?? $config->get(MainConfigNames::ScriptPath) . '/sitemap/');
        // The script puts the server in front of it.
        str_starts_with($url, '/')
            || Runner::error("Invalid URL path '$url'. Start it with /, e.g. /sitemap/.");
        $url = rtrim($url, '/') . '/';
        $flags = [
            "--fspath=$dir",
            "--urlpath=$url",
            '--skip-redirects',
            // The script compresses unless told not to.
            '--compress=' . (empty($assocArgs['compress']) ? 'no' : 'yes'),
        ];
        // Always listed: the script takes all namespaces with pages for an empty list.
        $namespaces = $this->namespaces();
        $namespaces
            || Runner::error('No namespace with pages may be indexed and read anonymously.');
        foreach ($namespaces as $namespace) {
            $flags[] = "--namespaces=$namespace";
        }
        // The ID the script would take by default escapes a hyphen as "?h", which breaks URLs.
        $wiki = (string) preg_replace('/[^\w.-]/', '-', WikiMap::getCurrentWikiDbDomain()->getId());
        $flags[] = "--identifier=$wiki";
        $this->maintenance(['generateSitemap', ...$flags]);
        $index = "sitemap-index-$wiki.xml";
        // The script only adds files, so a namespace left out now would stay in an older one.
        // Deleted afterwards, so a failed run leaves the old sitemap whole: this wiki's files
        // (per namespace before MediaWiki 1.47, per batch from then on) that the new index
        // doesn't list.
        $listed = (string) file_get_contents("$dir/$index");
        preg_match_all('#<loc>[^<]*/([^/<]+)</loc>#', $listed, $loc);
        $own = '/^sitemap-' . preg_quote($wiki, '/') . '-(NS_-?\d+-)?\d+\.xml(\.gz)?$/';
        $old = array_diff(preg_grep($own, scandir($dir) ?: []) ?: [], $loc[1]);
        foreach ($old as $name) {
            unlink("$dir/$name") || Runner::warning("Can't delete the old sitemap file '$name'.");
        }
        $server = (string) $this->services()->getUrlUtils()->getServer(PROTO_CANONICAL);
        Runner::success("Generated the sitemap. Its index is $server$url$index.");
    }

    /**
     * The namespaces of the sitemap: those $wgSitemapNamespaces lists, or else those with pages
     * that search engines may index, as robot policies say. Either way only those anonymous users
     * can read, because the files are served without permission checks.
     *
     * @return int[]
     */
    private function namespaces(): array
    {
        $anonymous = $this->services()->getUserFactory()->newAnonymous();
        $permissions = $this->services()->getPermissionManager();
        // False if not set; an empty list means the same.
        $listed = $this->services()->getMainConfig()->get(MainConfigNames::SitemapNamespaces);
        $namespaces = $listed ? array_map('intval', (array) $listed) : $this->indexable();
        return array_values(array_filter(
            $namespaces,
            static fn (int $namespace): bool => $permissions->userCan(
                'read',
                $anonymous,
                Title::makeTitle($namespace, 'Sitemap')
            )
        ));
    }

    /**
     * The namespaces with pages that search engines may index, as robot policies say.
     *
     * @return int[]
     */
    private function indexable(): array
    {
        $config = $this->services()->getMainConfig();
        $policies = (array) $config->get(MainConfigNames::NamespaceRobotPolicies);
        $default = self::index($config->get(MainConfigNames::DefaultRobotPolicy));
        $namespaces = $this->services()->getConnectionProvider()->getReplicaDatabase()
            ->newSelectQueryBuilder()
            ->select('page_namespace')
            ->distinct()
            ->from('page')
            ->orderBy('page_namespace')
            ->caller(__METHOD__)
            ->fetchFieldValues();
        return array_values(array_filter(
            array_map('intval', $namespaces),
            static fn (int $namespace): bool
                => (self::index($policies[$namespace] ?? '') ?? $default) !== 'noindex'
        ));
    }

    /**
     * The index or noindex a robot policy sets, if any. A namespace's policy overrides only what
     * it sets of the default, as in Article::formatRobotPolicy(), which moved between versions.
     *
     * @param string|array<string,string> $policy E.g. 'noindex,follow' or ['index' => 'noindex'].
     */
    private static function index(string|array $policy): ?string
    {
        $words = is_array($policy) ? [$policy['index'] ?? ''] : explode(',', $policy);
        $words = array_intersect(array_map('trim', $words), ['index', 'noindex']);
        return $words ? (string) end($words) : null;
    }
}
