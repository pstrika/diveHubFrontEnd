<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Sign in with Apple (Pablo, 2026-10-19 - required by App Review because
    // the app offers Google). client_id = the Services ID (web); the iOS
    // app's own tokens carry its bundle id instead (APPLE_IOS_BUNDLE_ID).
    // The client secret is generated from the .p8 key; APPLE_PRIVATE_KEY
    // holds its contents (literal \n allowed, for one-line app settings).
    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'client_secret' => env('APPLE_CLIENT_SECRET'),
        'redirect' => env('APPLE_REDIRECT_URI', 'https://divers-hub.com/login/apple/callback'),
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => str_replace('\\n', "\n", (string) env('APPLE_PRIVATE_KEY', '')),
        'ios_bundle_id' => env('APPLE_IOS_BUNDLE_ID'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // IndexNow (Bing, Yandex, Seznam, Naver - not Google, which has no
    // equivalent push API): tells search engines a URL changed instead of
    // waiting for their next crawl. The key doubles as proof of ownership -
    // it must also exist verbatim at public/{key}.txt, which IndexNow
    // fetches over HTTPS before accepting any submission using it.
    'indexnow' => [
        'key' => env('INDEXNOW_KEY'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI'),
    ],

    /**
     * The real support@divers-hub.com mailbox (Microsoft 365 via GoDaddy),
     * accessed app-only via Microsoft Graph - client credentials, no
     * interactive sign-in or mailbox password (Pablo, 2026-09-22: "use
     * this email address inside the conversation...a legit both way
     * communication channel"). App registration lives in divers-hub.com's
     * own tenant (Entra ID), NOT the tenant behind this Azure subscription
     * - those are two separate tenants, confirmed the hard way when the
     * first app registration attempt landed in the wrong one.
     */
    'graph' => [
        'tenant_id' => env('MS_GRAPH_TENANT_ID'),
        'client_id' => env('MS_GRAPH_CLIENT_ID'),
        'client_secret' => env('MS_GRAPH_CLIENT_SECRET'),
        'mailbox' => env('SUPPORT_MAILBOX'),
    ],

    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT'),
    ],

    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'api_key_sid' => env('TWILIO_API_KEY_SID'),
        'api_key_secret' => env('TWILIO_API_KEY_SECRET'),
        'from' => env('TWILIO_FROM_NUMBER'),
    ],

    // WhatsApp goes through the same Twilio account as SMS above, not
    // Meta's Graph API directly (2026-09-14: Pablo's WhatsApp Business
    // number is provisioned through Twilio, which wraps Meta's WhatsApp
    // Business Platform) - see App\Services\WhatsAppService. No separate
    // access token/phone number id to configure; just which of the
    // account's approved Content templates (content.twilio.com, confirmed
    // live via its Content API) to use for each kind of message. Content
    // SIDs aren't secret - they're just names - but stay env-overridable
    // in case a template is ever recreated.
    'whatsapp' => [
        // "trip_reminder_3_with_waiver" (whatsapp/card: header image, body
        // with 5 vars - name/site/operator/date/time - footer, "Trip
        // Details" (var 6, group slug) and "Sign Waiver" (var 7, operator
        // id -> the fixed-domain redirect at route('waiver.redirect'),
        // since WhatsApp's dynamic URL buttons only allow a fixed base
        // domain and operator waiver links live on the operators' own
        // separate domains). Submitted 2026-09-14, category MARKETING to
        // match the template Pablo built directly in Meta Business
        // Manager - that direct-in-Meta original doesn't sync into
        // Twilio's Content API on its own, so this is its own resource and
        // needed its own Meta review - approved 2026-09-14.
        //
        // IMPORTANT (2026-09-15, found via a real test send that came back
        // Twilio error 63049): "approved" only means Meta accepted the
        // content - it does NOT mean it delivers. Meta has blocked WhatsApp
        // MARKETING-category template messages to US recipients since April
        // 1, 2025, and this template is approved under that category, so
        // every send to a US number bounces as undelivered regardless of
        // retries. Confirmed the account/credentials/number are otherwise
        // fine by sending trip_reminder_2 (UTILITY) to the same number,
        // which delivered.
        //
        // Fixed 2026-09-15: an approved WhatsApp template can't be
        // recategorized in place (Twilio error 92009 - "recreate a new
        // template to make any changes"), so HX5d3a236a3d6d03242b812be6ec5eb334
        // "trip_reminder_3_with_waiver_utility" is a duplicate of the
        // original MARKETING-blocked content, submitted as UTILITY - Meta
        // approved it 2026-09-15 and a real test send to a US number came
        // back "delivered" (no error_code), so this is now the active SID.
        //
        // The old MARKETING-category original (HX3c63aba80c351d4a492df18b407b16cc)
        // is left below for reference only - never delivers to a US number.
        //
        // Other fallbacks, in order of how close a match they are:
        //   - HXc96f0ea171f85fca8b3ecaa3a00fb9a4 "trip_reminder_3" - same
        //     but without the Sign Waiver button. Also approved as
        //     MARKETING, so also blocked for US recipients until/unless it
        //     gets the same recategorization treatment.
        //   - HXe8039180c734c549ecc59fe2e0c343c1 "trip_reminder_2" - plain
        //     text, no image/buttons at all, category UTILITY, approved and
        //     confirmed delivering to a real US number 2026-09-15.
        //   - HXdb6d8053b6017f001e74d9787321dbdb - dead, first
        //     trip_reminder_3 attempt, submitted as UTILITY by mistake.
        'trip_reminder_content_sid' => env('TWILIO_WHATSAPP_TRIP_REMINDER_SID', 'HX5d3a236a3d6d03242b812be6ec5eb334'),
        // @mention in a group chat -> an immediate WhatsApp ping to the
        // person mentioned. No template exists for this yet - null until
        // one is created and approved, which is its own review separate
        // from the credentials/trip-reminder template above.
        'mention_content_sid' => env('TWILIO_WHATSAPP_MENTION_SID'),
        // Post-dive "how was your dive?" prompt - App\Console\Commands\
        // SendPostDiveFeedbackRequests. Variables: {{1}} name, {{2}}
        // operator, {{3}} date, {{4}} token - button URL is the fixed
        // https://divers-hub.com/dive-feedback/{{4}}.
        //
        // "trip_review_with_link_utility" (HXc5211c...) - category UTILITY,
        // approved 2026-10-05, confirmed via Twilio's own ApprovalRequests
        // API before wiring in. The FIRST attempt
        // (HXdca06f52071057f6dc3fffed29868b56, "copy_of_
        // trip_review_with_link_marketing") looked right and Twilio's
        // Console showed it "approved", but a real test send came back
        // undelivered/63049 - the ApprovalRequests endpoint showed its
        // actual category as MARKETING despite the name/intent, same trap
        // as trip_reminder_content_sid's history below. Lesson: don't
        // trust the Console's category selector:
        // GET content.twilio.com/v1/Content/{sid}/ApprovalRequests and
        // check the real "category" field, and do a real test send,
        // before ever wiring a new template's SID in here.
        'post_dive_feedback_content_sid' => env('TWILIO_WHATSAPP_POST_DIVE_FEEDBACK_SID', 'HXc5211c3214c96878266651fb96b3262c'),
    ],

    // "What's this?" species identification on dive photos (Pablo,
    // 2026-10-18). Off until ANTHROPIC_API_KEY is set in the App Service
    // settings. Sonnet 5.5: on Pablo's photos Haiku called a hogfish a
    // Spanish hogfish, Sonnet got it right (2026-10-18); ~2-3 cents a photo.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // Only for a key created outside a workspace (organization-level):
        // Anthropic then needs the workspace to bill (2026-10-18).
        'workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
        'species_model' => env('ANTHROPIC_SPECIES_MODEL', 'claude-sonnet-5-5'),
        'species_daily_limit' => (int) env('ANTHROPIC_SPECIES_DAILY_LIMIT', 0), // per diver per day; 0 = no limit
    ],

    // Dive videos live on Cloudflare Stream (Pablo, 2026-10-20). A user API
    // token with Stream:Edit. Off until both are set.
    'cloudflare_stream' => [
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'token' => env('CLOUDFLARE_STREAM_TOKEN'),
    ],

    // Read-only routes for Topside, the back office for dive operators
    // (docs/app-api/TOPSIDE.md).
    //
    // public_url is the address put in every response, whichever host
    // answered: Topside keeps these addresses and shows them to customers.
    //
    // token and allowed_operator_ids are here for the automated tests
    // only. The running site reads TOPSIDE_API_TOKEN and
    // TOPSIDE_ALLOWED_OPERATOR_IDS straight from the environment
    // (App\Support\TopsideSettings), so a change to either App Service
    // setting takes effect without rebuilding the config cache.
    'topside' => [
        'public_url' => env('TOPSIDE_PUBLIC_URL', 'https://divers-hub.com'),
        'token' => env('TOPSIDE_API_TOKEN'),
        'allowed_operator_ids' => env('TOPSIDE_ALLOWED_OPERATOR_IDS'),
    ],

    // "Sign in with Divers Hub" on Topside booking pages
    // (docs/app-api/TOPSIDE-SIGNIN.md). Like the block above, these are read
    // from the environment on every request (App\Support\TopsideSignInSettings);
    // only automated tests read them from here.
    'topside_signin' => [
        'secret' => env('TOPSIDE_SIGNIN_SECRET'),
        'client' => env('TOPSIDE_SIGNIN_CLIENT'),
        'return_url' => env('TOPSIDE_SIGNIN_RETURN_URL'),
        'allowed_user_ids' => env('TOPSIDE_SIGNIN_ALLOWED_USER_IDS'),
    ],

];
