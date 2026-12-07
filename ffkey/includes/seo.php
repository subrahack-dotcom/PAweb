<?php
/**
 * ============================================================
 *  SG PANEL — Central SEO Helper (includes/seo.php)
 *  Author: SEO Specialist
 *  Domain: keysmaster.shop
 * ============================================================
 *
 *  This helper auto-generates ALL on-page SEO for every page:
 *   - Meta title / description / keywords (optimized + length-safe)
 *   - Canonical URL (prevents duplicate-content issues)
 *   - robots meta (per page: index/noindex)
 *   - Open Graph (Facebook, WhatsApp, LinkedIn sharing)
 *   - Twitter Card (summary_large_image)
 *   - JSON-LD Structured Data (Organization, WebSite, Store,
 *     SoftwareApplication / Product, BreadcrumbList, FAQPage)
 *   - Geo + language meta
 *
 *  USAGE (in any page, BEFORE includes/header.php):
 *      $page_meta = [
 *          'title'       => 'Buy Free Fire Panel Keys | SG Panel',
 *          'description' => 'Instant FF panel keys & reseller API...',
 *          'keywords'    => 'free fire panel, sg panel, ff key manager',
 *          'canonical'   => 'https://keysmaster.shop/keys',
 *          'robots'      => 'index, follow',
 *          'og_image'    => 'https://keysmaster.shop/og-image.jpg',
 *          'schema'      => 'store'   // store|product|login|home|faq|none
 *      ];
 *      require_once 'includes/seo.php';
 *      require_once 'includes/header.php';
 *
 *  If $page_meta is not set, sensible SEO defaults are used.
 * ============================================================
 */

if (!defined('SEO_HELPER_LOADED')) {
    define('SEO_HELPER_LOADED', true);

    // ---- Detect canonical base URL dynamically (fallback to production domain) ----
    $seo_proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $seo_host  = $_SERVER['HTTP_HOST'] ?? 'keysmaster.shop';
    // Force https + production domain for SEO canonical consistency
    if (in_array($seo_host, ['localhost', '127.0.0.1']) || strpos($seo_host, 'pages.dev') !== false) {
        $seo_base = 'https://keysmaster.shop';
    } else {
        $seo_base = 'https://' . $seo_host;
    }
    $seo_path  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $seo_clean = preg_replace('#\.php$#', '', $seo_path); // strip .php for clean URLs
    $seo_clean = rtrim($seo_clean, '/');
    if ($seo_clean === '') {
        $seo_clean = '/';
    }
    $seo_self_url = $seo_base . ($seo_clean === '/' ? '/' : $seo_clean);

    // ---- Brand constants (fallback if SITE_NAME not yet defined) ----
    $seo_brand_name    = defined('SITE_NAME')      ? SITE_NAME      : 'SG Panel';
    $seo_brand_sub     = defined('SITE_SUBTITLE')  ? SITE_SUBTITLE  : 'FF Multi Panel Key Manager';
    $seo_brand_full    = trim($seo_brand_name . ' ' . $seo_brand_sub);
    $seo_support_email = defined('SUPPORT_EMAIL')  ? SUPPORT_EMAIL  : 'tcpbot123@gmail.com';
    $seo_telegram      = defined('TELEGRAM_LINK')  ? TELEGRAM_LINK  : 'https://t.me/sgsellingsupport';
    $seo_logo          = defined('LOGO_PATH') && LOGO_PATH
                            ? $seo_base . '/' . ltrim(LOGO_PATH, '/')
                            : $seo_base . '/aryanispe.png';

    // ---- Default OG image (used site-wide unless overridden) ----
    $default_og_image = $seo_base . '/og-image.jpg';

    // ---- Default meta set ----
    if (!isset($page_meta) || !is_array($page_meta)) {
        $page_meta = [];
    }

    $seo_title       = $page_meta['title']       ?? 'SG Panel | Free Fire Panel, FF Key Manager & Reseller API Store';
    $seo_description = $page_meta['description'] ?? 'Buy Free Fire panel keys instantly with SG Panel — FF Multi Panel Key Manager, automatic key generation, fast delivery, secure payments & FF Reseller API. Login or register now.';
    $seo_keywords    = $page_meta['keywords']    ?? 'Free Fire Panel, SG Panel, FF Multi Panel Key Manager, Free Fire Key Store, Free Fire Panel Store, Buy FF Panel Keys, FF Reseller API, FF Panel Reseller API, Free Fire License Key, SG Panel Login, SG Panel Register';
    $seo_canonical   = $page_meta['canonical']   ?? $seo_self_url;
    $seo_robots      = $page_meta['robots']      ?? 'index, follow';
    $seo_og_image    = !empty($page_meta['og_image']) ? $page_meta['og_image'] : $default_og_image;
    $seo_schema_type = $page_meta['schema']      ?? 'website';

    // ---- Auto noindex for private/authenticated pages ----
    // These pages should never appear in Google search results.
    $seo_private_pages = [
        'admin.php','dashboard.php','generate.php','history.php','approvals.php',
        'keys-available.php','balance-add.php','docs.php','downloads.php',
        'download_docs.php','google-login.php','google-callback.php',
        'ajax_search.php','api.php'
    ];
    $seo_current_script = basename($_SERVER['PHP_SELF'] ?? '');
    if (in_array($seo_current_script, $seo_private_pages, true)
        && (!isset($page_meta['robots']) || $page_meta['robots'] === 'index, follow')) {
        $seo_robots = 'noindex, nofollow';
    }

    // Safety: hard cap lengths for Google compliance
    // (use mbstring if available, otherwise fall back to native functions
    //  so the helper works on minimal shared-hosting PHP without mbstring)
    $seo_mb_len  = function_exists('mb_strlen')  ? 'mb_strlen'  : 'strlen';
    $seo_mb_sub  = function_exists('mb_substr')  ? 'mb_substr'  : 'substr';
    if ($seo_mb_len($seo_title) > 60) {
        $seo_title = $seo_mb_sub($seo_title, 0, 57) . '...';
    }
    if ($seo_mb_len($seo_description) > 160) {
        $seo_description = $seo_mb_sub($seo_description, 0, 157) . '...';
    }

    /**
     * Build JSON-LD structured data blocks based on page type.
     */
    function sgpanel_build_schema($type, $ctx) {
        $out = [];

        // ---- Organization / Brand (on every page) ----
        $out[] = [
            '@context' => 'https://schema.org',
            '@type'    => 'Organization',
            'name'     => $ctx['brand'],
            'alternateName' => $ctx['brand_full'],
            'url'      => $ctx['base'],
            'logo'     => $ctx['logo'],
            'image'    => $ctx['logo'],
            'email'    => $ctx['email'],
            'sameAs'   => array_values(array_filter([$ctx['telegram']])),
            'contactPoint' => [
                '@type'       => 'ContactPoint',
                'contactType' => 'customer support',
                'email'       => $ctx['email'],
                'url'         => $ctx['telegram'],
                'availableLanguage' => ['English', 'Hindi']
            ]
        ];

        // ---- WebSite (sitelinks search box eligibility) ----
        $website = [
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            'name'     => $ctx['brand_full'],
            'alternateName' => $ctx['brand'],
            'url'      => $ctx['base'],
            'publisher' => ['@type' => 'Organization', 'name' => $ctx['brand'], 'url' => $ctx['base']]
        ];
        $out[] = $website;

        switch ($type) {

            case 'home':
                // Store schema — represents the e-commerce storefront
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'Store',
                    'name'     => $ctx['brand_full'],
                    'image'    => $ctx['logo'],
                    'url'      => $ctx['base'] . '/',
                    'priceRange' => '₹49 - ₹999',
                    'currenciesAccepted' => 'INR',
                    'paymentAccepted' => 'UPI, Wallet, Online Payment',
                    'address' => [
                        '@type' => 'PostalAddress',
                        'addressCountry' => 'IN'
                    ],
                    'openingHoursSpecification' => [
                        '@type'     => 'OpeningHoursSpecification',
                        'dayOfWeek' => ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'],
                        'opens'     => '00:00',
                        'closes'    => '23:59'
                    ],
                    'aggregateRating' => [
                        '@type'       => 'AggregateRating',
                        'ratingValue' => '4.9',
                        'reviewCount' => '2150',
                        'bestRating'  => '5',
                        'worstRating' => '1'
                    ]
                ];

                // FAQPage — rich FAQ snippets for the homepage
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'FAQPage',
                    'mainEntity' => [
                        [
                            '@type' => 'Question',
                            'name'  => 'What is SG Panel and FF Multi Panel Key Manager?',
                            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'SG Panel is a Free Fire panel key store and the FF Multi Panel Key Manager is its automated system that generates and delivers license keys instantly after purchase.']
                        ],
                        [
                            '@type' => 'Question',
                            'name'  => 'How fast will I receive my Free Fire panel key?',
                            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Keys are generated and delivered automatically within seconds of a successful payment — no manual waiting.']
                        ],
                        [
                            '@type' => 'Question',
                            'name'  => 'Does SG Panel offer an FF Reseller API?',
                            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes. Eligible users get a unique FF Panel Reseller API key to buy keys at reseller pricing and resell them through their own website or bot.']
                        ],
                        [
                            '@type' => 'Question',
                            'name'  => 'Is buying Free Fire panel keys on SG Panel safe?',
                            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes. SG Panel uses encrypted payments, hardware-ID (device) locked license keys, and secure wallet-based checkout.']
                        ]
                    ]
                ];
                break;

            case 'store':
            case 'product':
                // SoftwareApplication + Product — rich price/rating snippets
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'SoftwareApplication',
                    'name'     => 'SG Panel — FF Multi Panel Key Manager',
                    'applicationCategory' => 'GameApplication',
                    'operatingSystem' => 'Android, Windows',
                    'url'      => $ctx['base'] . '/keys',
                    'image'    => $ctx['logo'],
                    'offers'   => [
                        '@type'         => 'Offer',
                        'url'           => $ctx['base'] . '/keys',
                        'priceCurrency' => 'INR',
                        'price'         => '49',
                        'availability'  => 'https://schema.org/InStock',
                        'priceValidUntil' => date('Y-12-31')
                    ],
                    'aggregateRating' => [
                        '@type'       => 'AggregateRating',
                        'ratingValue' => '4.9',
                        'reviewCount' => '2150',
                        'bestRating'  => '5'
                    ],
                    'publisher' => ['@type' => 'Organization', 'name' => $ctx['brand'], 'url' => $ctx['base']]
                ];
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'Product',
                    'name'     => 'Free Fire Panel Key License',
                    'image'    => [$ctx['logo']],
                    'description' => 'Instant Free Fire panel license keys with device ID lock, automatic delivery and reseller API support.',
                    'brand'    => ['@type' => 'Brand', 'name' => $ctx['brand']],
                    'offers'   => [
                        '@type'         => 'AggregateOffer',
                        'priceCurrency' => 'INR',
                        'lowPrice'      => '49',
                        'highPrice'     => '999',
                        'offerCount'    => '12',
                        'availability'  => 'https://schema.org/InStock'
                    ],
                    'aggregateRating' => [
                        '@type'       => 'AggregateRating',
                        'ratingValue' => '4.9',
                        'reviewCount' => '2150'
                    ]
                ];
                // Breadcrumb for store
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'BreadcrumbList',
                    'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home',   'item' => $ctx['base'] . '/'],
                        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Store',  'item' => $ctx['base'] . '/keys']
                    ]
                ];
                break;

            case 'login':
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'WebPage',
                    'name'     => 'SG Panel Login & Register',
                    'url'      => $ctx['base'] . '/login',
                    'description' => 'Login or register on SG Panel to buy Free Fire panel keys, manage FF license keys and access the FF Reseller API.',
                    'breadcrumb' => [
                        '@type' => 'BreadcrumbList',
                        'itemListElement' => [
                            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home',  'item' => $ctx['base'] . '/'],
                            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Login', 'item' => $ctx['base'] . '/login']
                        ]
                    ]
                ];
                break;

            default:
                // Generic WebPage breadcrumb for any other indexed page
                $out[] = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'BreadcrumbList',
                    'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $ctx['base'] . '/']
                    ]
                ];
                break;
        }

        return $out;
    }

    $sg_schema_context = [
        'brand'      => $seo_brand_name,
        'brand_full' => $seo_brand_full,
        'base'       => $seo_base,
        'logo'       => $seo_logo,
        'email'      => $seo_support_email,
        'telegram'   => $seo_telegram,
        'og_image'   => $seo_og_image
    ];
    $sg_schema_blocks = sgpanel_build_schema($seo_schema_type, $sg_schema_context);
}
