![SEO for Craft CMS](resources/imgs/banner.jpg)

# SEO for Craft CMS

SEO for Craft does three things that will help your sites SEO, and does them really damn well:

1. [**Optimisation Field Type**](#the-field-type) - Helps your clients write better optimised copy, and manage other SEO meta.
2. [**Sitemap**](#the-sitemap) - Generates an always up-to-date XML sitemap automatically, with controls for customisation.
3. [**Redirects**](#the-redirects) - Quickly and easily manage 301 & 302 redirects. Especially useful when migrating from an old site.

[Click here for the **Craft 2** version.](https://github.com/ethercreative/seo/tree/v2)

### The Field Type

The SEO field type helps give users an idea of how their page will look in Google, and how their pages content scores when compared to a specific keyword.

The field type allows users to manage the meta of their page in one simple and easy to use input that has the added bonus of giving them an idea of how their page will show up in a Google search.

The field also contains a *Focus Keyword* input and *Page Score*. This is used to workout how relevant a keyword or phrase is to your entry and how well the page is likely to do in a search for that keyword.

The Page Score also contains a breakdown of your entries score, and tips on where it can be improved.

![SEO for Craft CMS](resources/imgs/fieldtype.jpg)

![SEO Social](resources/imgs/fieldtype-social.jpg)

![SEO Advanced](resources/imgs/fieldtype-advanced.jpg)

### The Sitemap

SEO for Craft boasts an extremely powerful, yet simple to use Sitemap manager. With automatic support for all your site’s sections and categories (with localisations taken into account), and the ability to easily add custom URLs (useful for public templates that aren’t content managed), keeping your sitemap up-to-date has never been easier.

With SEO for Craft’s sitemap manager you have complete control over what content you want to have appear on your sitemap as well as managing its change frequency and priority in your site.

![SEO Sitemap](resources/imgs/sitemap.jpg)

### The Redirects

When moving from your old, awful site to your shiny new Craft one, you’ll want to make sure that all your old pages are redirected to their new counterparts. Redirects are easy to manage with SEO for Craft.

SEO for Crafts redirect manager lets you easily add 301 & 302 redirects, with full .htaccess style regex support!

The destination can be on another site of the same install. Where sites live in sub-folders (`/en/`, `/nl/`), a destination that starts with a site’s folder goes to that site, so URI `en/old-page` To `nl/nieuwe-pagina` works. A full URL works for any site.

Each site’s list shows its first 100 redirects, with a search box and a “Show more” button. Dragging redirects into a new order needs the whole list, so load all of them first.

A visitor’s query string (campaign tags, for example) doesn’t stop a redirect from matching, and is passed on to the destination. To redirect one specific query string, include it in the URI.

Redirects support [PCRE regex syntax](http://php.net/manual/en/reference.pcre.pattern.syntax.php). By default, all `/` and `?` not inside parenthesis are escaped. To prevent any escaping include the opening and closing forward slashes and flags: `/^blog$/i`. All redirects are given the insensitive flag, unless overwritten.

**Redirect Regex Example**  
To redirect from `blog/2016/my-post` to `news/my-post` you would add the following redirect:

URI: `blog/([0-9]{4})/(.*)` To: `news/$2`

![SEO Redirects](resources/imgs/redirects.jpg)

## Installation & Usage

Clone this repo into `craft/plugins/seo`.

### Using Composer

**Easy way**

`composer require ether/seo`

**Alternative way**
1. Append `"ether/seo": "^3.1.0"` to the `require` hash of `composer.json`
2. `composer update`
3. Install via CP in `/admin/settings/plugins`

Before using the SEO field type, you’ll need to ensure all the settings are correct. You can find the settings under the SEO plugin menu in the sidebar, or via the plugin menu.

### Environment Setup

By default only an environment named `production` (Craft’s convention) is open to search engines. Every other environment, and any environment with dev mode on, gets `X-Robots-Tag: none, noimageindex` on every response and the same value in the robots meta tag, to keep staging and development copies out of search results.

The environment name comes from Craft’s `CRAFT_ENVIRONMENT` environment variable. If your live environment is called something else, list it in `config/seo.php`:

```php
<?php

return [
    // Environments search engines may index. Use '*' to never block by environment.
    'productionEnvironments' => ['production', 'live'],

    // Set to false to stop sending the canonical URL as a `Link` response header.
    'canonicalHeader' => true,

    // Set to false to leave `<link rel="canonical">` out of the default meta template.
    'canonicalTag' => true,
];
```

While indexing is blocked, the SEO field’s Advanced tab says so.

### Fieldtype Usage

Replace your `title` tag, and any other SEO related meta tags with `{% hook "seo" %}`. That's it!

This assumes that you will be creating a variable call `seo` in your templates that will return either the SEO field or a custom SEO object (see below). You can modify the output of this hook by setting your own SEO Meta Template in the SEO Settings. You can [view the default template here](https://github.com/ethercreative/seo/blob/v3/src/templates/_seo/meta.twig).

### How meta output works (what the hook renders)

- **Automatic field detection**: The default meta template will try to find your SEO field automatically using `getSeoField('seo')`. If your field handle is not `seo`, pass it: `getSeoField('mySeoHandle')`. If nothing is found, it falls back to `craft.seo.custom(siteName, '')`.
- **Meta tags included**:
  - `<title>` from your SEO field’s title tokens or fallback
  - `<meta name="description">`
  - Open Graph tags (title, description, image, site name, locale, alternates)
  - Twitter Card tags (summary_large_image)
  - `<meta name="robots">` when applicable (see Robots section below)
  - `<link rel="canonical">`
- **Canonical also as a header**: In addition to the `<link rel="canonical">`, the plugin adds an HTTP `Link: <...>; rel="canonical"` header on every frontend response.

Tip: If you prefer to use an SEO object directly (e.g. for non-element templates), set a variable named `seo` in your template to `craft.seo.custom(...)` or include your element’s field value, and the hook will use it.

### Open Graph type

`og:type` is `website` by default. To change it for a template, set `ogType` before the hook runs. In a template that extends a layout, put it at the top, outside any block:

```twig
{% extends '_layout' %}
{% set ogType = 'article' %}
```

### Custom SEO Object

In some cases, you will not have access to an SEO field, but will want to set the page title, description, & socials. You can do this by creating a custom SEO object using the function below:

```twig
craft.seo.custom(
    'The Page Title',
    'The page description',
    null,

    // Social media - Any missing fields (excluding images) will be populated by the values above
    {
        twitter: { image: myImageField.first() },
        facebook: { title: '', description: '', image: myImageField.first() },
    }
)
```

alternatively pass an object as the first parameter. This will be used in place of an element.

```twig
craft.seo.custom(
    {
        title: 'The Page Title',
        someField: 'Hello world!',
    },
    'The page description'
)
```

All parameters are optional.

### Changing part of an entry’s SEO

To change one or two values and keep everything else as the editor saved it, use `with()` on the field’s value. Set the result as `seo` before the hook runs:

```twig
{% set seo = entry.seo.with({
    description: entry.summary,
    social: {
        facebook: { image: entry.heroImage.one() },
        twitter: { image: entry.heroImage.one() },
    },
}) %}
```

`with()` accepts `title`, `description`, `robots` (a list or a comma-separated string), `canonical` and, per network under `social`, `title`, `description` and `image`. A `title` is used as given, with no suffix added. Social titles and descriptions the editor left alone follow the new title and description.

### Social images from an existing field

If your entries already have an image field, the SEO field can use it. In the SEO field’s settings, put the handle of that assets field in **Social Image Field** (for example `heroImage`). When the author hasn’t chosen a social image, the first image in that field is used, ahead of the default social image.

### Title tokens

An editor can empty an unlocked part of the title in the snippet, for example to leave the site name off one page. An emptied part stays empty, shown struck through in the snippet until it is typed into again.

### Robots, noindex and robots.txt

- **Environment protection**
  - Outside your production environments (see [Environment Setup](#environment-setup)), or whenever Craft’s `devMode` is on, every response gets an `X-Robots-Tag: none, noimageindex` header and the rendered `<meta name="robots">` says the same.

- **Per‑entry robots directives (noindex, nofollow, etc.)**
  - In the entry editor, open your SEO field → Advanced tab → toggle the directives you need. Available switches include `noindex`, `nofollow`, `noarchive`, `nosnippet`, `notranslate`, `noimageindex`.
  - These map directly to the `<meta name="robots" content="...">` output. When present, the plugin also mirrors them via the `X-Robots-Tag` header.
  - If the element has an `expiryDate`, the plugin adds `unavailable_after: <date>` to the meta and headers automatically.

- **Global defaults**
  - Set the default robots directives in SEO → Settings → Robots, or per field in the field’s settings. Elements without directives of their own use the field’s defaults, then the global ones; you can override per entry in the Advanced tab.

- **robots.txt**
  - The plugin serves `robots.txt` at `/robots.txt` and renders it from the template you configure in SEO → Settings → Robots.
  - You can use any Craft Twig variables and a `seo` object that contains SEO settings. The default template includes your sitemap URL and blocks everything outside production, for example:

    ```twig
    {# Sitemap URL #}
    Sitemap: {{ url(seo.sitemapName ~ '.xml') }}

    {# Disallows #}
    {% if craft.seo.indexingBlocked %}
    User-agent: *
    Disallow: /
    {% else %}
    User-agent: *
    Disallow: /cpresources/
    {% endif %}
    ```

- **llms.txt**
  - To serve an `/llms.txt` (a plain-text guide to the site for AI tools, see [llmstxt.org](https://llmstxt.org)), write its template in SEO → Settings → Robots. It is Markdown with the same Twig variables as robots.txt. Nothing is served while the template is empty, so a static file or a route of your own keeps working.

### Canonical URLs

- Set a canonical URL per entry in the SEO field → Advanced tab. Leave blank to fall back to the current page URL.
- Output is provided both as `<link rel="canonical" href="...">` and as an HTTP `Link` header, which some crawlers prefer.
- To leave the tag out of the default meta template, for a site that outputs its own, set `canonicalTag` to `false` in `config/seo.php`.
- To leave the header out, set `canonicalHeader` to `false` in `config/seo.php`. The plugin also leaves it out when your template has already sent a canonical `Link` header of its own.

### Using a custom meta template

- In SEO → Settings, set a custom Meta Template to fully control the markup the `{% hook "seo" %}` renders. The `seo` variable is a `SeoData` object with properties like `title`, `description`, `social.twitter`, `social.facebook`, `robots`, `canonical`, and `expiry` that you can use in your Twig.
- If you don’t provide a template, the built-in one at `seo/_seo/meta` is used.

## Upcoming Features

If you have a feature suggestion, [leave an issue](https://github.com/ethercreative/seo/issues) with the prefix `[FR]`.  

---

Copyright © 2016 Ether Creative <hello@ethercreative.co.uk>

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the “Software”), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED “AS IS”, WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
