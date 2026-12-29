<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Website;
use App\Validation\Input;

/**
 * The pages that the edge proxy and a new website show in place of the website (docs/edge.md):
 *
 * - "maintenance": the page of the maintenance mode;
 * - "suspended": the page of a website of a suspended customer;
 * - "stopped": the page of a website that its owner stopped;
 * - "newWebsite": the first page of a new PHP website, before the owner uploads the files;
 * - "bandwidth": the page of a website with a bandwidth block (BandwidthBlocks). It has the brand
 *   of the customer and the built-in texts (BANDWIDTH): a brand cannot change them.
 *
 * The panel makes each page with the brand of the customer: the name, the colour, the support
 * email and the panel domain (Branding), and a title and a message for each page. The default
 * brand of the panel and each reseller can change the title and the message. A text is always
 * plain text: the panel never puts HTML of a reseller on the domain of a customer. A reseller that
 * changed no text gets the built-in texts, never the texts of the administrator, so that a
 * customer of a reseller never sees the hosting company (as for Branding).
 */
final class EdgePages
{
    public const PAGES = ['maintenance', 'suspended', 'stopped', 'newWebsite'];

    /** The built-in texts. */
    public const DEFAULTS = [
        'maintenance' => [
            'title' => 'This website is in maintenance',
            'message' => 'We are making changes to this website. Please come back soon.',
        ],
        'suspended' => [
            'title' => 'This website is not available',
            'message' => 'This website is suspended.',
        ],
        'stopped' => [
            'title' => 'This website is not available',
            'message' => 'The owner of this website stopped it. Please come back later.',
        ],
        'newWebsite' => [
            'title' => 'This website is ready',
            'message' => 'Upload your files with SFTP or the file manager to replace this page.',
        ],
    ];

    /** The texts of the bandwidth page. They agree with the built-in page of the agent (caddy.BandwidthPage). */
    public const BANDWIDTH = [
        'title' => 'This website is not available',
        'message' => 'The website has used the traffic of its hosting plan for this month.',
    ];

    /** The setting with the texts of the default brand. A reseller keeps its texts in customers.edge_pages. */
    private const SETTING = 'edge_pages';

    /** The largest number of websites that get the new pages after a change of the texts. */
    public const REAPPLY_LIMIT = 500;

    /**
     * The texts that a brand saved: null is the default brand of the panel, else a reseller.
     * A page or a field that the brand did not change is not in the value.
     *
     * @return array<string, array{title?: string, message?: string}>
     */
    public static function saved(?Customer $reseller): array
    {
        $saved = $reseller ? ($reseller->edge_pages ?? []) : (array) Setting::get(self::SETTING, []);
        $out = [];
        foreach (self::PAGES as $page) {
            foreach (['title', 'message'] as $field) {
                $value = $saved[$page][$field] ?? null;
                if (is_string($value) && $value !== '') {
                    $out[$page][$field] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * Saves the texts of a brand. A null or empty text goes back to the built-in text.
     *
     * @param  array<string, array{title?: ?string, message?: ?string}>  $texts
     */
    public static function save(?Customer $reseller, array $texts): void
    {
        $saved = self::saved($reseller);
        foreach ($texts as $page => $fields) {
            foreach (['title', 'message'] as $field) {
                if (! array_key_exists($field, $fields)) {
                    continue;
                }
                $value = $fields[$field];
                if (is_string($value) && trim($value) !== '') {
                    $saved[$page][$field] = trim($value);
                } else {
                    unset($saved[$page][$field]);
                }
            }
            if (($saved[$page] ?? null) === []) {
                unset($saved[$page]);
            }
        }
        if ($reseller) {
            $reseller->update(['edge_pages' => $saved ?: null]);
        } else {
            Setting::put(self::SETTING, $saved);
        }
    }

    /** The validation rules of a change of the texts (EdgePageController). */
    public static function rules(): array
    {
        $rules = ['pages' => ['required', 'array:'.implode(',', self::PAGES)]];
        foreach (self::PAGES as $page) {
            $rules["pages.{$page}"] = ['sometimes', 'array:title,message'];
            $rules["pages.{$page}.title"] = ['sometimes', 'nullable', 'string', Input::rule('edgePageTitle')];
            $rules["pages.{$page}.message"] = ['sometimes', 'nullable', 'string', Input::rule('edgePageMessage')];
        }

        return $rules;
    }

    /**
     * The title and the message of one page of a brand, with the built-in text for each field
     * that the brand did not change.
     *
     * @return array{title: string, message: string}
     */
    public static function text(?Customer $reseller, string $page): array
    {
        return [...self::DEFAULTS[$page], ...(self::saved($reseller)[$page] ?? [])];
    }

    /**
     * The HTML of a page for a customer. $message replaces the message of the brand, for
     * example the message of the maintenance mode of one website.
     *
     * @param  array{title?: ?string, message?: ?string}  $text  texts that replace the saved texts (a preview)
     */
    public static function render(string $page, ?Customer $customer, array $text = [], ?string $message = null): string
    {
        $reseller = Branding::resellerOf($customer);
        $saved = $page === 'bandwidth' ? self::BANDWIDTH : self::text($reseller, $page);
        $title = ($text['title'] ?? null) ?: $saved['title'];
        $body = $message ?: (($text['message'] ?? null) ?: $saved['message']);
        $brand = Branding::forCustomer($customer);
        $name = (string) $brand['name'];
        $colour = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $brand['colour']) ? $brand['colour'] : Branding::COLOUR;
        $panel = Branding::panelUrl($customer);
        $email = is_string($brand['supportEmail'] ?? null) && filter_var($brand['supportEmail'], FILTER_VALIDATE_EMAIL) ? $brand['supportEmail'] : null;

        // Encode curly braces too so user-supplied text cannot introduce Caddy placeholders
        // ({file.*}, {env.*}, {http.request.*}) when served via Caddy's static_response handler.
        $e = fn (string $s) => str_replace(
            ['{', '}'],
            ['&#123;', '&#125;'],
            htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')
        );
        $paragraphs = '';
        foreach (preg_split('/\R\s*\R/u', trim($body)) ?: [] as $p) {
            $paragraphs .= '<p>'.implode('<br>', array_map($e, preg_split('/\R/u', trim($p)) ?: [])).'</p>';
        }
        $contact = $email ? ' or email <a href="mailto:'.$e($email).'">'.$e($email).'</a>' : '';
        $footer = match ($page) {
            'suspended', 'stopped', 'bandwidth' => '<p>Are you the owner of this website? <a href="'.$e($panel).'">Sign in to '.$e($name).'</a>'.$contact.'.</p>',
            'newWebsite' => '<p>Hosted by '.$e($name).'. The owner manages this website at <a href="'.$e($panel).'">'.$e(preg_replace('#^https://#', '', $panel)).'</a>.</p>',
            default => '',
        };

        return '<!doctype html>'."\n"
            .'<html lang="en-GB">'."\n"
            .'<meta charset="utf-8">'."\n"
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'."\n"
            .'<meta name="robots" content="noindex">'."\n"
            .'<title>'.$e($title).'</title>'."\n"
            .'<style>'
            .':root{color-scheme:light dark;--brand:'.$colour.'}'
            .'body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f5f6f8;color:#1b1f24;line-height:1.55}'
            .'header{background:var(--brand);color:#fff;padding:16px 24px;font-weight:600;font-size:1.05rem}'
            .'main{max-width:40rem;margin:14vh auto 0;padding:0 24px}'
            .'h1{font-size:1.9rem;line-height:1.25;margin:0 0 16px;letter-spacing:-.01em}'
            .'p{margin:0 0 12px;font-size:1.05rem}'
            .'footer{max-width:40rem;margin:32px auto 48px;padding:16px 24px 0;color:#5b6470;font-size:.95rem}'
            .'footer p{font-size:inherit}'
            .'a{color:var(--brand)}'
            .'@media (prefers-color-scheme:dark){body{background:#15181c;color:#e7eaee}footer{color:#a2abb6}a{color:#9cc0ff}}'
            .'</style>'."\n"
            .'<body>'."\n"
            .'<header>'.$e($name).'</header>'."\n"
            .'<main><h1>'.$e($title).'</h1>'.$paragraphs.'</main>'."\n"
            .($footer !== '' ? '<footer>'.$footer.'</footer>'."\n" : '')
            .'</body>'."\n"
            .'</html>'."\n";
    }

    /** The page of a stopped website: the page of a suspension, or the page of a stop by its owner. */
    public static function stoppedPage(Website $website): string
    {
        $suspended = $website->stopped_by_suspension || ($website->customer?->isSuspended() ?? false);

        return self::render($suspended ? 'suspended' : 'stopped', $website->customer);
    }

    /** The page of a website with a bandwidth block. */
    public static function bandwidthPage(Website $website): string
    {
        return self::render('bandwidth', $website->customer);
    }

    /** The maintenance page of a website, with the message of the website when it has one. */
    public static function maintenancePage(Website $website): string
    {
        return self::render('maintenance', $website->customer, [], WebsiteEdge::of($website)['maintenance']['message']);
    }

    /** The first page of a new website. */
    public static function newWebsitePage(Website $website): string
    {
        return self::render('newWebsite', $website->customer);
    }

    /**
     * After a change of a brand: the websites that show a page get the new name, colour,
     * support email or panel domain at once.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function brandChanged(?Customer $reseller, array $before, array $after, JobDispatcher $jobs): int
    {
        $shown = fn (array $brand) => array_intersect_key($brand, array_flip(['name', 'colour', 'supportEmail', 'panelDomain']));

        return $shown($before) == $shown($after) ? 0 : self::reapply($reseller, $jobs);
    }

    /**
     * After the start or the end of a suspension: a website that its owner stopped before gets
     * the page of the suspension, and then the page of the stop again. The panel stops and starts
     * the other websites, and that job has the right page (WebsiteEdge::forJob).
     */
    public static function suspensionChanged(JobDispatcher $jobs, Website $website): void
    {
        if ($website->status === WebsiteStatus::Stopped && ! $website->stopped_by_suspension && $website->isPublic() && $website->server) {
            $jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, ['websiteId' => $website->id, 'unixUser' => $website->unix_user], 'Set the pages of the website', $website);
        }
    }

    /**
     * Sends the new pages to the websites of a brand that show one now: the stopped websites,
     * the websites in maintenance mode and the websites with a bandwidth block. The other
     * websites get the new pages with their next job. Null is the default brand: the customers
     * with no reseller. The customers of a reseller are the reseller and its direct customers
     * that are not resellers (Branding::brandCustomerIds): a sub-reseller has its own brand.
     * Gives the number of jobs.
     */
    public static function reapply(?Customer $reseller, JobDispatcher $jobs): int
    {
        $customers = $reseller
            ? Branding::brandCustomerIds($reseller)
            : Customer::whereNull('reseller_id')->where('role', '!=', 'reseller')->pluck('id');
        $count = 0;
        $websites = Website::with(['server', 'customer'])->whereIn('customer_id', $customers)->whereNotNull('server_id')
            ->whereIn('status', [WebsiteStatus::Stopped, WebsiteStatus::Running])->orderBy('id')->get();
        foreach ($websites as $website) {
            $shows = $website->status === WebsiteStatus::Stopped || WebsiteEdge::maintenanceOn($website) || $website->bandwidth_blocked;
            if (! $shows || ! $website->isPublic() || ! $website->server || $count >= self::REAPPLY_LIMIT) {
                continue;
            }
            $jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, ['websiteId' => $website->id, 'unixUser' => $website->unix_user], 'Set the pages of the website', $website);
            $count++;
        }

        return $count;
    }
}
