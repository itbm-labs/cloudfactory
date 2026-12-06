package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"path/filepath"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The page cache of a website in the edge proxy (docs/edge.md#page-cache). The value is part of
// the edge settings of the website (edge.go). A purge removes the pages of the website from the
// cache: the panel starts one after a deploy and after other changes of the files, and the
// must-use plugin of WordPress sends one through the edge hooks when the content changes.

// checkCache checks the page cache of a website. No value is no page cache.
func checkCache(c *agentv1.WebsiteCache) error {
	if c == nil {
		return nil
	}
	var errs []error
	if t := c.GetTtlSeconds(); t < validate.MinLowCacheTtl || t > validate.MaxCacheTtl {
		errs = append(errs, fmt.Errorf("the time of the page cache must be %d to %d seconds", validate.MinLowCacheTtl, validate.MaxCacheTtl))
	}
	if len(c.GetExclude()) > validate.MaxCacheExcludePaths {
		errs = append(errs, fmt.Errorf("the page cache can exclude %d paths", validate.MaxCacheExcludePaths))
	}
	for _, p := range c.GetExclude() {
		errs = append(errs, validate.SecurityPath(p))
	}
	return errors.Join(errs...)
}

// edgeCache gives the page cache of the edge route. The values are checked.
func edgeCache(c *agentv1.WebsiteCache) *caddy.Cache {
	if c == nil {
		return nil
	}
	return &caddy.Cache{TTL: int(c.GetTtlSeconds()), Exclude: c.GetExclude()}
}

// purgeSite removes the pages of the domains of a website from the page cache. The redirect
// domains have no pages.
func (d *Deps) purgeSite(ctx context.Context, s *Site) error {
	return d.Edge.Purge(ctx, d.site(s.Website, s.Port).Hosts)
}

// PurgeCache removes the pages of a website from the page cache, for a purge from the website
// (edgehooks.Server). A website with no page cache has no pages.
func (d *Deps) PurgeCache(ctx context.Context, websiteID string) error {
	site, err := d.State.Get(websiteID)
	if err != nil {
		return err
	}
	if site == nil || site.Website == nil {
		return edgehooks.ErrUnknownWebsite
	}
	if site.Website.GetEdge().GetCache() == nil {
		return nil
	}
	return d.purgeSite(ctx, site)
}

// PurgeWebsiteCache removes the pages of a website from the page cache, and writes or removes
// the must-use plugin of WordPress.
func (d *Deps) PurgeWebsiteCache(req *agentv1.PurgeWebsiteCacheRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Purge the page cache", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if site == nil || site.Website == nil {
				return ErrUnknownWebsite
			}
			if err := d.purgeSite(ctx, site); err != nil {
				return err
			}
			d.syncCachePlugin(ctx, site)
			return nil
		}},
	}}, nil
}

// cachePluginName is the file of the must-use plugin in wp-content/mu-plugins.
const cachePluginName = "cloudfactory-cache.php"

// cachePluginMark is in the must-use plugin. The agent removes only a file with it.
const cachePluginMark = "Cloudfactory page cache"

// writeCachePlugin writes the must-use plugin from stdin, as the user of the website, in a
// WordPress site. A directory with no wp-content is not WordPress, and a symbolic link is not
// changed.
const writeCachePlugin = `d="$1/wp-content"
[ -d "$d" ] && [ ! -L "$d" ] || exit 0
[ -e "$d/mu-plugins" ] || mkdir "$d/mu-plugins" || exit 1
[ -d "$d/mu-plugins" ] && [ ! -L "$d/mu-plugins" ] || exit 0
f="$d/mu-plugins/` + cachePluginName + `"
[ -L "$f" ] && exit 0
cat >"$f.tmp" && mv -f "$f.tmp" "$f"`

// removeCachePlugin removes the must-use plugin, when the file is the plugin of the agent.
const removeCachePlugin = `f="$1/wp-content/mu-plugins/` + cachePluginName + `"
[ -f "$f" ] && [ ! -L "$f" ] && grep -q '` + cachePluginMark + `' "$f" && rm -f "$f"
exit 0`

// syncCachePlugin writes the must-use plugin in a WordPress site with a page cache, and removes
// it from a site with no page cache. The plugin only helps: an error is in the log, and the
// pages stay in the cache until their time ends.
func (d *Deps) syncCachePlugin(ctx context.Context, s *Site) {
	w := s.Website
	if d.CacheToken == nil || w == nil || !isPHP(w) || w.GetWorker() {
		return
	}
	root := filepath.Join(d.Host.AppDir(w.GetUnixUser()), strings.TrimPrefix(documentRoot(w), "/app"))
	var err error
	if w.GetEdge().GetCache() != nil && s.Port != 0 {
		_, err = d.Run.RunInput(ctx, cachePluginFile(d.CacheToken(w.GetId())), "runuser", "-u", w.GetUnixUser(), "--", "sh", "-c", writeCachePlugin, "sh", root)
	} else {
		_, err = d.Run.Run(ctx, "runuser", "-u", w.GetUnixUser(), "--", "sh", "-c", removeCachePlugin, "sh", root)
	}
	if err != nil {
		slog.Warn("the must-use plugin of the page cache", "website", w.GetId(), "err", err)
	}
}

// cachePluginFile gives the must-use plugin with the purge token of the website. The plugin
// notes the changes of the content in a request, and sends one purge at the end of the request
// to the purge path on the home domain of the site (caddy.CachePurgePath).
func cachePluginFile(token string) string {
	return strings.NewReplacer("{{TOKEN}}", token, "{{PATH}}", caddy.CachePurgePath, "{{HEADER}}", caddy.PurgeTokenHeader, "{{MARK}}", cachePluginMark).Replace(cachePlugin)
}

const cachePlugin = `<?php
/**
 * Plugin Name: Cloudfactory page cache
 * Description: Purges the page cache of the edge proxy when the content of the website changes.
 * Version: 1
 *
 * {{MARK}}. Cloudfactory writes this file when the page cache of the website is on, and
 * removes it when the page cache is off. Do not change the file: Cloudfactory writes it again.
 */

defined('ABSPATH') || exit;

final class Cloudfactory_Page_Cache
{
    const TOKEN = '{{TOKEN}}';

    /** @var bool True when the content changed in this request. */
    private static $changed = false;

    public static function start()
    {
        foreach ([
            '_core_updated_successfully',
            'activated_plugin',
            'customize_save_after',
            'deactivated_plugin',
            'deleted_comment',
            'delete_term',
            'edit_comment',
            'edited_term',
            'switch_theme',
            'transition_comment_status',
            'update_option_blogdescription',
            'update_option_blogname',
            'update_option_page_for_posts',
            'update_option_page_on_front',
            'update_option_permalink_structure',
            'update_option_posts_per_page',
            'update_option_show_on_front',
            'update_option_sidebars_widgets',
            'upgrader_process_complete',
            'woocommerce_product_set_stock',
            'woocommerce_product_set_stock_status',
            'woocommerce_variation_set_stock',
            'woocommerce_variation_set_stock_status',
            'wp_update_nav_menu',
        ] as $hook) {
            add_action($hook, [self::class, 'changed']);
        }
        add_action('transition_post_status', [self::class, 'postStatus'], 10, 3);
        add_action('deleted_post', [self::class, 'deletedPost'], 10, 2);
        add_action('wp_insert_comment', [self::class, 'newComment'], 10, 2);
        add_action('shutdown', [self::class, 'purge']);
    }

    public static function changed()
    {
        self::$changed = true;
    }

    /** A post that visitors can see, or could see before the change. */
    public static function postStatus($new, $old, $post)
    {
        if (($new === 'publish' || $old === 'publish') && self::visible($post)) {
            self::$changed = true;
        }
    }

    public static function deletedPost($id, $post = null)
    {
        if ($post instanceof WP_Post && $post->post_status === 'publish' && self::visible($post)) {
            self::$changed = true;
        }
    }

    /** A new comment that is approved. Other comments change nothing that visitors see. */
    public static function newComment($id, $comment)
    {
        if ($comment instanceof WP_Comment && (string) $comment->comment_approved === '1') {
            self::$changed = true;
        }
    }

    private static function visible($post)
    {
        return $post instanceof WP_Post && ! wp_is_post_revision($post) && ! wp_is_post_autosave($post)
            && is_post_type_viewable($post->post_type);
    }

    /** One purge at the end of a request with changes. */
    public static function purge()
    {
        if (! self::$changed) {
            return;
        }
        self::$changed = false;
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return;
        }
        wp_remote_request('https://' . $host . '{{PATH}}', [
            'method' => 'PURGE',
            'headers' => ['{{HEADER}}' => self::TOKEN],
            'timeout' => 5,
            'redirection' => 0,
        ]);
    }
}

Cloudfactory_Page_Cache::start();
`
