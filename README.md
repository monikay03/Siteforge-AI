# SiteForge AI — AI Builds My Website

SiteForge AI helps a business owner collect details, links, and files in a private workspace, review sourced facts, and turn verified information into a website.

## Stack

- Laravel 11, PHP 8.2+, Blade, MySQL
- Tailwind CSS via CDN for the current prototype UI
- Groq (default), optional Gemini, and Google Programmable Search credentials are read from `.env`; never commit `.env`
- PDF text extraction uses `smalot/pdfparser`; DOCX text uses the PHP zip and DOM extensions (no Composer package)
- PHPUnit 11 is installed as a development dependency for the Laravel verification suite

## Setup

1. Install PHP 8.2+, Composer, MySQL, and Node.js/npm if you plan to replace the Tailwind CDN with a compiled asset build.
2. Run `composer install`.
3. Copy `.env.example` to `.env` only if `.env` does not already exist; keep existing environment values.
4. Set the MySQL connection in `.env` and create the `website_builder` database.
5. Set `GROQ_API_KEY` and `GROQ_MODEL` for website copy generation. For web search, configure both `SEARCH_API_KEY` and `SEARCH_ENGINE_ID` for Google Programmable Search. The app explains when web search is not configured.
6. Run `php artisan key:generate` when `APP_KEY` is empty, then `php artisan migrate` and `php artisan serve`.
7. Register at `/register`.

## Phase 1

- Email/password registration, login, logout, CSRF protection, and session regeneration
- Authenticated dashboard with project counts and recent workspaces
- Business profile for name, city, website, Google Business listing, phone, email, address, description, and social links
- Private uploads: PDF, DOCX, TXT, CSV, JPG, PNG, and WebP; up to 8 files and 10 MB per file
- Upload metadata and extracted text in MySQL; original files in Laravel private local storage
- Ownership checks for project pages and changes

## Phase 2

- User-submitted HTTP/HTTPS links are fetched without following redirects; private/reserved IP destinations are blocked
- HTML and text content are captured with a bounded body size; PDF URLs and uploaded PDFs use the PDF parser
- Google Programmable Search results are stored as unverified candidates and fetched only after the owner confirms the match
- Blocked sources, including social sites, remain visible with a manual details/file-upload alternative
- Candidate phone, email, address, opening-hours, and price facts are stored with their source evidence and excerpt
- Different values for the same fact key are marked as conflicts; owner confirmation selects one value and rejects competing values

## Phase 3

- Groq Chat Completions produces JSON using `GROQ_MODEL`; set `AI_PROVIDER=groq` (the default)
- Groq requests use strict JSON Schema mode for currently documented compatible models and JSON Object mode for other models; both use `store: false` and application-side structure validation
- Requests include business name/city, a locally redacted description, readable owner source text, and owner-confirmed price/opening-hours facts; source text with unresolved/rejected extracted facts is withheld
- Phone, email, and address are excluded from AI requests; confirmed values are attached to the website locally. Original private upload files are never sent to the AI provider
- Generated data includes a cited hero headline/tagline/description, about text, service cards, and optional “why choose us” points; unknown or uncited copy remains omitted and appears as questions
- Confirmed opening hours and prices render from local verified facts; confirmed contact details and owner social URLs are attached locally. Testimonials remain omitted until verified testimonial evidence is supported
- Business category guides the layout. Original uploaded photos remain private and are served only in the owner preview or for a published site; captions, alt text, ordering, and removal are managed by the owner
- Optional Unsplash search selects category-specific illustrative stock photos for the hero and gallery when no owner photos exist. The default selection targets one hero plus four gallery photos (restaurants) or six for portfolio-heavy categories. Without a usable stock result, a category-matched local illustration keeps the hero populated and is labeled as illustrative artwork. Owner uploads take priority, image selections are saved with the draft, and the owner can request another selection from the workspace.
- Draft generation and full/section regeneration are available from the project workspace

Groq setup in `.env` (keep the key out of source control):

```dotenv
AI_PROVIDER=groq
GROQ_API_KEY=your-groq-api-key
GROQ_MODEL=your-enabled-groq-model-id
```

The model ID must be enabled for your Groq account. Strict JSON Schema mode is selected for Groq's documented compatible models; other models use JSON Object mode, which guarantees JSON syntax but not schema adherence. The app validates the returned structure before saving. To temporarily use the preserved Gemini integration, set `AI_PROVIDER=gemini` and configure `GEMINI_API_KEY` (and optionally `GEMINI_MODEL`).

## Phase 4

- Edit the tagline, about text, services, and contact block from the project workspace
- Choose Luxury Editorial, Modern Minimal, Premium Boutique, Creative Contemporary, or Elegant Traditional; preview changes against the actual owner copy and photos, then save the selected design for both private preview and public publishing
- Each website design has its own typography, navigation treatment, hero composition, service cards, gallery layout, about and testimonial styling, contact presentation, and footer; existing Ocean, Forest, and Sunset values continue to render through compatible design mappings
- Category-aware headings and layouts adapt only to saved services, owner photos or attributed illustrative stock images, gallery, opening hours, verified prices, and contact options
- Luxury Editorial, Modern Minimal, Premium Boutique, and Elegant Traditional use distinct hero compositions and theme-specific service, gallery, about, testimonial, contact, and footer treatments; Creative Contemporary remains unchanged
- Reorder controls were removed from service and page section management. Existing saved page order remains intact while section visibility, editing, and service add/remove controls continue to work
- Switch the embedded preview between desktop, tablet, and mobile widths; the preview renders the same page as publishing without editor controls
- Upload and manage gallery photos, including alt text, captions, ordering, and removal
- Draft snapshots are stored in `project_revisions` before edits, regenerations, theme changes, and restores; restore a recent snapshot from the workspace

Run `php artisan migrate` to create the additive `project_revisions` table.

## Phase 5

- Publishing assigns a randomized, unique business slug so businesses with the same name can each have a public URL
- Public pages are served only while the project status is `published`; unpublishing immediately makes the URL return 404 while retaining the slug for republishing
- Private previews require the owner session and are marked `noindex`; public pages include basic description and canonical metadata
- Publish/unpublish actions are rate limited

Deploying publicly still requires a reachable Laravel host, a production `APP_URL`, HTTPS, and a configured production MySQL connection. Run the migration command above during deployment.

### Optional illustrative stock photography

Add an Unsplash access key to the server `.env` to enable category-matched illustrative imagery:

```dotenv
UNSPLASH_ACCESS_KEY=your-unsplash-access-key
```

Keep the key private and do not expose it to browser code. The app uses the Unsplash API, saves selected photo metadata with the project, displays API-provided image URLs with photographer attribution, and makes the required download-tracking call when it selects a photo. If the key is missing, the API is unavailable, or an image URL later fails, websites use a relevant category-matched local illustration when available. Those illustrations are clearly identified as artwork and are not presented as photos of the business. Uploaded owner photos take priority and their display placement can be assigned as hero, gallery, or kept private; changing placement never deletes the original upload. Unsplash demo keys have a low hourly request limit, so use the API in line with its [documentation](https://unsplash.com/documentation) and [API guidelines](https://help.unsplash.com/en/articles/2511245-unsplash-api-guidelines).

The project workspace separates unresolved questions into Pending and In Progress, and keeps resolved items in a collapsed history. Explicit owner resolution is retained across refreshes and reopens when new related evidence arrives. Source and contact details are not silently treated as verified.

## Phase 6 increment

- Custom owner-authored sections support FAQ, testimonials, gallery, portfolio, pricing, team, features, statistics, CTA, and custom content templates. Add, edit, duplicate, hide, reorder, and delete actions create revisions. Testimonial sections require the owner to confirm that quotes are genuine and approved for publication.
- Services have structured name, description, owner-entered optional price, uploaded photo, and accessible move/remove controls; they render as cards without replacing the rest of the website draft.
- Owners can opt into a public inquiry form. Validated, rate-limited submissions are stored in the additive `inquiries` table and are visible only in the authenticated project inbox, where owners can mark them read or delete them.
- Business category now includes education and training alongside beauty, restaurant, portfolio, professional, retail, and general local business layouts.
- DOCX text extraction is supported when the PHP zip and DOM extensions are enabled. No additional Composer package is used.

Apply the additive inquiry table with `php artisan migrate`.

The `business_facts` table and profile migration are additive. Keep earlier migrations and project data in place; run `php artisan migrate` to apply new migrations.

## Phase 7: Guided question resolution

- AI and legacy questions are normalized by `QuestionResolution` into structured types with stable IDs, explanation, source references, destination page/section/field, and a concrete action. Equivalent service questions merge while distinct work (such as service details and service prices) remains separate.
- The workspace shows Pending, In Progress, and Resolved states plus counts and a progress bar. “Resolve Now” records In Progress and navigates to the right project workspace anchor; it never marks a question resolved by itself. Saved profile/service/gallery data or an explicit source-review action determines completion.
- Source questions link to the original link/upload record and show the extracted evidence. Upload downloads remain private and owner-scoped. Blocked or unreadable links/files are surfaced with a manual-entry/upload alternative.
- Stable anchors, scroll positioning, keyboard focus, and a temporary teal highlight guide the owner to the target. If a target is absent, the page explains the fallback and moves to Business Information.
- The `design_styles` column was added by an additive migration; run `php artisan migrate`. No Composer dependency was added.

## Golden rule

Search results are leads, not identity proof. Unsupported claims must stay out of generated pages. Fact extraction produces review candidates; values require owner confirmation before they are treated as verified.

## Next

This is an incremental prototype. Richer category-specific template structures, complete SEO editing, expanded accessibility/security review, and broader end-to-end coverage remain planned. Publishing changes the Laravel project status; an internet-accessible website still requires deploying this app and setting `APP_URL` to the public HTTPS domain.
