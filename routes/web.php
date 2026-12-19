<?php

use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ItemsController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\SessionsController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserManagementController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\GoogleController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

/*Route::get('/', function () {
	return redirect('Landing');
	//return view('pages.Landing', ['SEO' => true]);
    //return redirect('sign-in');
	//return redirect('Trips');
})->middleware('guest');*/

// Front door. Pablo (9.21.1): an installed PWA relaunches at "/" even with a
// valid session, so a signed in member goes to their dashboard and the shared
// guest user to the trip board. Everyone else gets the redesigned home page
// (HomeController::index, same URL, route name and SEO metadata as before).
// Signed-in users get a tiny splash-then-redirect page instead of a bare
// 302 (Pablo, 2026-09-19: relaunching the PWA showed a blank screen for a
// couple of seconds while the invisible redirect resolved and the real,
// much heavier destination page loaded - see BootRedirect.blade.php).
Route::get('/', function (\Illuminate\Http\Request $request) {
    if (auth()->check()) {
        $to = route(auth()->id() == 5 ? 'Trips' : 'MyDashboard');
        return view('pages.BootRedirect', ['to' => $to]);
    }
    return app(\App\Http\Controllers\HomeController::class)->index($request);
})->name('/');


Route::get('sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');
Route::get('cron/send-group-reminders', [\App\Http\Controllers\CronController::class, 'sendGroupReminders']);
Route::get('cron/send-group-activity-digest', [\App\Http\Controllers\CronController::class, 'sendGroupActivityDigest']);
Route::get('cron/detect-cancelled-trips', [\App\Http\Controllers\CronController::class, 'detectCancelledTrips']);
Route::get('cron/send-scheduled-newsletters', [\App\Http\Controllers\CronController::class, 'sendScheduledNewsletters']);
Route::get('cron/sync-support-inbox', [\App\Http\Controllers\CronController::class, 'syncSupportInbox']);
Route::get('cron/apply-group-auto-add-rules', [\App\Http\Controllers\CronController::class, 'applyGroupAutoAddRules']);
Route::get('cron/send-post-dive-feedback-requests', [\App\Http\Controllers\CronController::class, 'sendPostDiveFeedbackRequests']);
Route::get('cron/send-dive-photo-reminders', [\App\Http\Controllers\CronController::class, 'sendDivePhotoReminders']);
// Manual-trigger only, not on a schedule - see CronController::photosWebCopies().
Route::get('cron/photos-web-copies', [\App\Http\Controllers\CronController::class, 'photosWebCopies']);
// Manual-trigger only, not on a schedule - see CronController::indexNowSubmitAll().
Route::get('cron/indexnow-submit-all', [\App\Http\Controllers\CronController::class, 'indexNowSubmitAll']);
// Manual-trigger only, not on a schedule - see CronController::backfillGroupFacebookPosts().
Route::get('cron/backfill-group-facebook-posts', [\App\Http\Controllers\CronController::class, 'backfillGroupFacebookPosts']);
Route::get('cron/sync-trip-sites-pivot', [\App\Http\Controllers\CronController::class, 'syncTripSitesPivot']);
// Hit automatically as the last step of every deploy (main_divehub.yml), not manual/scheduled - see CronController::optimizeCache().
Route::get('cron/optimize-cache', [\App\Http\Controllers\CronController::class, 'optimizeCache']);
// Also a deploy step (runs right before optimize-cache) - see CronController::migrate().
Route::get('cron/migrate', [\App\Http\Controllers\CronController::class, 'migrate']);

// Newsletter one-click unsubscribe/resubscribe - reached from a signed link
// in the email itself, not a logged-in session (the diver may be reading
// mail on a device they've never signed into), so this must stay outside
// 'auth'. 'signed' (Illuminate\Routing\Middleware\ValidateSignature) checks
// the URL::signedRoute() signature rather than a session - see
// NewsletterController.
Route::get('newsletter/unsubscribe/{user}', [\App\Http\Controllers\NewsletterController::class, 'unsubscribe'])->name('Newsletter.unsubscribe')->middleware('signed');
Route::get('newsletter/resubscribe/{user}', [\App\Http\Controllers\NewsletterController::class, 'resubscribe'])->name('Newsletter.resubscribe')->middleware('signed');

// Twilio's own webhook - configured against the Twilio number in the
// Twilio Console (Messaging configuration), not something a diver visits.
// No auth (Twilio isn't a logged-in user) and CSRF-exempt (see
// VerifyCsrfToken) - Twilio signs its requests instead, which this doesn't
// verify yet (a hardening step for later, not required for this to work).
Route::post('webhooks/twilio/inbound', [\App\Http\Controllers\TwilioWebhookController::class, 'inbound'])->name('webhooks.twilio.inbound');

/* Support - public; the App Store Support URL for the iPhone app */
Route::get('Support', function () {
    $SEO = [
        "title" => "Support | Divers Hub",
        "desc" => "Help for Divers Hub and the Logbook by Divers Hub iPhone app: contact, dive computer downloads, Apple Watch dives and your data.",
        "canonical" => route("Support"),
    ];
    return view('pages.Support', compact('SEO'));
})->middleware('guest')->name('Support');

// Public page for the Logbook app (SEO audit, 2026-10-24): /Logbook is
// members-only, so the app had no page search engines or app-store
// reviewers could read.
Route::get('DiveLogApp', function () {
    $SEO = [
        "title" => "Logbook by Divers Hub – Free Dive Log App",
        "desc" => "A free dive log for iPhone and the web: Bluetooth downloads, Garmin, Shearwater, MacDive and Apple Watch imports, and every computer on one chart.",
        "canonical" => route("DiveLogApp"),
    ];
    return view('pages.DiveLogApp', compact('SEO'));
})->middleware('guest')->name('DiveLogApp');

/* Privacy Policy */
Route::get('PrivacyPolicy', function () {
    $SEO = [
        "title" => "Privacy Policy | Divers Hub",
        "desc" => "Read the Divers Hub privacy policy to learn how we collect, use and protect your information.",
        "canonical" => route("PrivacyPolicy"),
    ];
    return view('pages.PrivacyPolicy', compact('SEO'));
})->middleware('guest')->name('PrivacyPolicy');

Route::get('TermsOfUse', function () {
    $SEO = [
        "title" => "Terms of Use | Divers Hub",
        "desc" => "Read the terms of use governing your access to Divers Hub, the Florida scuba diving community platform.",
        "canonical" => route("TermsOfUse"),
    ];
    return view('pages.TermsOfUse', compact('SEO'));
})->middleware('guest')->name('TermsOfUse');

Route::get('DataDeletion', function () {
    $SEO = [
        "title" => "Data Deletion Instructions | Divers Hub",
        "desc" => "How to request deletion of your data from Divers Hub, including data connected via Facebook Login.",
        "canonical" => route("DataDeletion"),
    ];
    return view('pages.DataDeletion', compact('SEO'));
})->middleware('guest')->name('DataDeletion');

// The pre-relaunch homepage. "/" is the homepage now, so /home 301s there
// instead of competing with it as a second indexable page (SEO audit,
// 2026-09-28). Name kept so route('home') links still resolve.
Route::permanentRedirect('home', '/')->name('home');

// SEO here was a copy-paste of the Landing page's generic Florida-diving
// copy - none of it actually described this tool, so it never had a real
// shot at ranking for gas-planning searches (Pablo, 2026-09-19: "Best Gases
// [is a] VERY important page that need[s] to have strong SEO...a HUGE
// asset to divers").
Route::get('gasplanning', function () {
	$SEO = [
        "title" => "Best Gas Mix Calculator (Nitrox & Trimix) | Divers Hub",
        "desc" => "Find your best nitrox and trimix mixes for free: MOD, END, PPO2, gas density and standard-mix matching for bottom, travel and deco gases.",
        "keywords" => "best gas mix calculator, nitrox calculator, trimix calculator, MOD calculator, best mix diving, gas density calculator, END calculator, scuba gas planning tool",
		"canonical" => route("gasplanning"),
    ];
    return view('pages.GasPlanning', compact('SEO'));
})->name('gasplanning');

// Gas Blending (Pablo, 2026-10-17): 3 blending calculators (Blend Standard
// Trimix, Top Off, Bleed Down) sharing one page with a dh-channel-chip tab
// switcher - see config/gas_blends.php for the named mix presets. A
// standalone "Blend Helitrox" tool existed briefly but was folded back into
// Trimix (2026-10-17: "the helitrox calculator is redundant" once Trimix
// got a configurable bank gas - normoxic mixes are just Trimix target
// presets now, see gas_blends.php's own comment). The blend math itself is
// still pure client-side arithmetic (public/assets/js/gas-blending.js) -
// GasBlendingController exists only to hand the view candidate dive shops
// for the "who can fill this" suggestion (2026-10-17: needs a real
// mysql_trips query, which a bare closure can't do). Open to all
// registered users, no admin/personal gate.
Route::get('GasBlending', [App\Http\Controllers\GasBlendingController::class, 'index'])->name('GasBlending');

// Wreck Trek: see WreckTrekController for why api/ lives in this file.
Route::get('Tools/WreckTrek', [App\Http\Controllers\WreckTrekController::class, 'index'])->middleware('auth')->name('WreckTrek');
Route::get('api/wrecktrek', [App\Http\Controllers\WreckTrekController::class, 'data'])->middleware('auth')->name('WreckTrek.data');
Route::get('api/wrecktrek/routes/{id}', [App\Http\Controllers\WreckTrekController::class, 'show'])->whereNumber('id')->middleware('auth');
Route::post('api/wrecktrek/routes', [App\Http\Controllers\WreckTrekController::class, 'store'])->middleware('auth');
Route::put('api/wrecktrek/routes/{id}', [App\Http\Controllers\WreckTrekController::class, 'update'])->whereNumber('id')->middleware('auth');
Route::delete('api/wrecktrek/routes/{id}', [App\Http\Controllers\WreckTrekController::class, 'destroy'])->whereNumber('id')->middleware('auth');
Route::get('wreck-treks', [App\Http\Controllers\WreckTrekManageController::class, 'index'])->middleware('auth')->name('wreck-treks.index');
Route::post('wreck-treks', [App\Http\Controllers\WreckTrekManageController::class, 'store'])->middleware('auth')->name('wreck-treks.store');
Route::put('wreck-treks/{id}', [App\Http\Controllers\WreckTrekManageController::class, 'update'])->whereNumber('id')->middleware('auth')->name('wreck-treks.update');
Route::delete('wreck-treks/{id}', [App\Http\Controllers\WreckTrekManageController::class, 'destroy'])->whereNumber('id')->middleware('auth')->name('wreck-treks.destroy');
Route::post('wreck-treks/{id}/wrecks', [App\Http\Controllers\WreckTrekManageController::class, 'addWreck'])->whereNumber('id')->middleware('auth')->name('wreck-treks.wrecks.add');
Route::delete('wreck-treks/{id}/wrecks/{siteId}', [App\Http\Controllers\WreckTrekManageController::class, 'removeWreck'])->whereNumber('id')->whereNumber('siteId')->middleware('auth')->name('wreck-treks.wrecks.remove');
Route::post('wreck-treks/{id}/rebars', [App\Http\Controllers\WreckTrekManageController::class, 'addRebar'])->whereNumber('id')->middleware('auth')->name('wreck-treks.rebars.add');
Route::delete('wreck-treks/{id}/rebars/{n}', [App\Http\Controllers\WreckTrekManageController::class, 'removeRebar'])->whereNumber('id')->whereNumber('n')->middleware('auth')->name('wreck-treks.rebars.remove');
Route::post('wreck-treks/{id}/aids', [App\Http\Controllers\WreckTrekManageController::class, 'addAid'])->whereNumber('id')->middleware('auth')->name('wreck-treks.aids.add');
Route::delete('wreck-treks/{id}/aids/{n}', [App\Http\Controllers\WreckTrekManageController::class, 'removeAid'])->whereNumber('id')->whereNumber('n')->middleware('auth')->name('wreck-treks.aids.remove');
Route::post('edit-site/{id}/trek', [App\Http\Controllers\WreckTrekAdminController::class, 'saveWreck'])->whereNumber('id')->middleware('auth')->name('site-trek.save');
Route::post('edit-site/{id}/trek/legs', [App\Http\Controllers\WreckTrekAdminController::class, 'storeLeg'])->whereNumber('id')->middleware('auth')->name('site-trek.legs.store');
Route::put('trek-legs/{leg}', [App\Http\Controllers\WreckTrekAdminController::class, 'updateLeg'])->whereNumber('leg')->middleware('auth')->name('site-trek.legs.update');
Route::delete('trek-legs/{leg}', [App\Http\Controllers\WreckTrekAdminController::class, 'destroyLeg'])->whereNumber('leg')->middleware('auth')->name('site-trek.legs.destroy');

// /Landing is the same page as / (the redesigned home) and keeps its canonical on /.
Route::get('Landing', [App\Http\Controllers\HomeController::class, 'index'])->middleware('guest')->name('Landing');

/* Google SSO Routes */
Route::get('login/google', [GoogleController::class, 'redirectToGoogle'])->name('login.google');
Route::get('login/google/callback', [GoogleController::class, 'handleGoogleCallback']);
// Sign in with Apple (2026-10-19). Apple POSTs the answer; that bounces to the GET.
Route::get('login/apple', [App\Http\Controllers\Auth\AppleController::class, 'redirect'])->name('login.apple');
// Apple's cross-site form_post arrives without our (SameSite=Lax) session
// cookie; no session here, or a fresh one would overwrite the real one
// before the bounce to the GET below.
Route::post('login/apple/callback', [App\Http\Controllers\Auth\AppleController::class, 'callbackPost'])
    ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \App\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class]);
Route::get('login/apple/callback', [App\Http\Controllers\Auth\AppleController::class, 'callback'])->name('login.apple.callback');

/* Routes for diveHub */
// Unnamed on purpose: every route('Trips') call in the app builds a dated
// URL by string-appending '/'.$date to the base route below, never by
// Laravel's own named-route parameters - this one only needs to match the
// URL pattern. It used to carry the same 'Trips' name as the line below,
// which silently collided (duplicate route names) and was the one thing
// blocking php artisan route:cache from ever working at all (Pablo,
// 2026-10-05 performance investigation - production had been running with
// zero route caching for this exact reason).
Route::get('Trips/{date}', 'App\Http\Controllers\TripsController@show')->middleware('guest');
Route::get('Trips/', 'App\Http\Controllers\TripsController@show')->middleware('guest')->name('Trips');
// Indexable schedule pages per area and per kind of dive (SEO audit,
// 2026-10-24): the next 7 days from every operator, see DiveTripsController.
Route::get('DiveTrips', 'App\Http\Controllers\DiveTripsController@index')->middleware('guest')->name('DiveTrips');
Route::get('DiveTrips/{slug}', 'App\Http\Controllers\DiveTripsController@show')->middleware('guest')->where('slug', '[a-z0-9-]+')->name('DiveTrips.show');

Route::middleware(['auth', 'admin'])->group(function () {
    // Define admin-only routes here
    // Example:
    // Route::get('/admin/dashboard', 'AdminController@dashboard');
	Route::get('PlatformHealth/', 'App\Http\Controllers\OperatorController@showHealth')->middleware('auth')->name('PlatformHealth');

	Route::get('users-management', [UserManagementController::class, 'index'])->middleware('auth')->name('users');
	Route::get('add-new-user', [UserManagementController::class, 'create'])->middleware('auth')->name('add.user');
	Route::post('add-new-user', [UserManagementController::class, 'store'])->middleware('auth');
	Route::get('edit-user/{id}',[UserManagementController::class, 'edit'])->middleware('auth')->name('edit.user');
	Route::post('edit-user/{id}',[UserManagementController::class, 'update'])->middleware('auth');
	Route::post('users-management/{id}',[UserManagementController::class, 'destroy'])->middleware('auth')->name('delete.user');

	Route::get('DeleteDiveSite/{id}', 'App\Http\Controllers\SiteController@delete')->middleware('auth');
	Route::get('DeleteDiveSite', 'App\Http\Controllers\SiteController@delete')->middleware('auth')->name('DeleteDiveSite');

	Route::get('DeletePic/{id}', 'App\Http\Controllers\SiteController@deletePic')->middleware('auth');
	Route::get('DeletePic', 'App\Http\Controllers\SiteController@deletePic')->middleware('auth')->name('DeletePic');

	Route::get('admin/messages', [\App\Http\Controllers\AdminMessagesController::class, 'index'])->name('admin.messages.index');
	Route::get('admin/messages/poll', [\App\Http\Controllers\AdminMessagesController::class, 'poll'])->name('admin.messages.poll');
	Route::get('admin/messages/thread/{contact}', [\App\Http\Controllers\AdminMessagesController::class, 'thread'])->name('admin.messages.thread')->where('contact', '.*');
	Route::get('admin/messages/users/search', [\App\Http\Controllers\AdminMessagesController::class, 'searchUsers'])->name('admin.messages.searchUsers');
	Route::post('admin/messages/send', [\App\Http\Controllers\AdminMessagesController::class, 'send'])->name('admin.messages.send');
	Route::post('admin/messages/invite', [\App\Http\Controllers\AdminMessagesController::class, 'sendInvite'])->name('admin.messages.invite');

});

// Deco planner and My Calendar render for guests (show, then gate); saving actions below stay on 'auth'.
// {id} is constrained to digits only (Pablo, 2026-09-19 bugfix: "the open a
// dive does not [work]") - without it, this wildcard registered ahead of
// DecoPlanner/plans below swallowed literal requests to that path too
// (Laravel matches route-by-route in registration order), sending
// GET/DELETE DecoPlanner/plans into NDLController@show with id="plans"
// instead of the new list/delete plan endpoints.
Route::get('DecoPlanner/{id}', 'App\Http\Controllers\NDLController@show')->where('id', '[0-9]+')->middleware('guest');
Route::get('DecoPlanner', 'App\Http\Controllers\NDLController@show')->middleware('guest')->name('DecoPlanner');
Route::get('DecoPlannerImperial/{id}', 'App\Http\Controllers\NDLController@showImperial')->where('id', '[0-9]+')->middleware('guest');
Route::get('DecoPlannerImperial', 'App\Http\Controllers\NDLController@showImperial')->middleware('guest')->name('DecoPlannerImperial');
Route::get('DecoPlannerMetric/{id}', 'App\Http\Controllers\NDLController@showMetric')->where('id', '[0-9]+')->middleware('guest');
Route::get('DecoPlannerMetric', 'App\Http\Controllers\NDLController@showMetric')->middleware('guest')->name('DecoPlannerMetric');

// Multi Dive Planner (Pablo, 2026-10-13) - up to 4 separate dives with a
// surface interval between each. Registered members only, no guest
// accounts (2026-10-16; admins only before): 'auth' here (not 'guest' like
// the single-dive planner above) + a guest-account check in every
// MultiDivePlannerController action. Same {id} numeric constraint as before.
Route::get('MultiDivePlanner/{id}', 'App\Http\Controllers\MultiDivePlannerController@show')->where('id', '[0-9]+')->middleware('auth');
Route::get('MultiDivePlanner', 'App\Http\Controllers\MultiDivePlannerController@show')->middleware('auth')->name('MultiDivePlanner');
Route::get('MultiDivePlannerImperial/{id}', 'App\Http\Controllers\MultiDivePlannerController@showImperial')->where('id', '[0-9]+')->middleware('auth');
Route::get('MultiDivePlannerImperial', 'App\Http\Controllers\MultiDivePlannerController@showImperial')->middleware('auth')->name('MultiDivePlannerImperial');
Route::get('MultiDivePlannerMetric/{id}', 'App\Http\Controllers\MultiDivePlannerController@showMetric')->where('id', '[0-9]+')->middleware('auth');
Route::get('MultiDivePlannerMetric', 'App\Http\Controllers\MultiDivePlannerController@showMetric')->middleware('auth')->name('MultiDivePlannerMetric');

// rEvo CCR Build-up checklist (Pablo, 2026-10-15) - 'auth' middleware +
// $this->authorize('ccrChecklistAccess', User::class) in every
// CcrChecklistController action, restricted to Pablo's own account only
// (Pablo, 2026-10-17: "make ONLY available to my user pstrika@gmail.com
// (nobody else - not even platform admins)"), NOT the admin-only
// enforcement MultiDivePlanner above uses.
Route::get('CcrChecklist', 'App\Http\Controllers\CcrChecklistController@index')->middleware('auth')->name('CcrChecklist');
// {stage}: build | closed | prejump | postdive (Zach, 2026-11-10). Optional
// and defaulting to build, so the old CcrChecklist/New link is unchanged.
Route::get('CcrChecklist/New/{stage?}', 'App\Http\Controllers\CcrChecklistController@create')->where('stage', '[a-z]+')->middleware('auth')->name('CcrChecklist.create');
Route::post('CcrChecklist/unit', 'App\Http\Controllers\CcrChecklistController@storeUnit')->middleware('auth')->name('CcrChecklist.unit');
Route::put('CcrChecklist/unit/{uuid}', 'App\Http\Controllers\CcrChecklistController@updateUnit')->middleware('auth')->name('CcrChecklist.unit.update');
Route::delete('CcrChecklist/unit/{uuid}', 'App\Http\Controllers\CcrChecklistController@retireUnit')->middleware('auth')->name('CcrChecklist.unit.retire');
// The diver's own steps (Zach, 2026-11-10): add, reword, move, remove.
Route::get('CcrChecklist/Customize/{stage}', 'App\Http\Controllers\CcrChecklistController@customize')->where('stage', '[a-z]+')->middleware('auth')->name('CcrChecklist.customize');
Route::post('CcrChecklist/Customize/{stage}', 'App\Http\Controllers\CcrChecklistController@storeCustom')->where('stage', '[a-z]+')->middleware('auth')->name('CcrChecklist.custom.store');
Route::put('CcrChecklist/custom/{uuid}', 'App\Http\Controllers\CcrChecklistController@updateCustom')->middleware('auth')->name('CcrChecklist.custom.update');
Route::post('CcrChecklist/Customize/{stage}/layout', 'App\Http\Controllers\CcrChecklistController@layoutAction')->where('stage', '[a-z]+')->middleware('auth')->name('CcrChecklist.layout');
Route::delete('CcrChecklist/custom/{uuid}', 'App\Http\Controllers\CcrChecklistController@destroyCustom')->middleware('auth')->name('CcrChecklist.custom.destroy');
Route::post('CcrChecklist/scrubber', 'App\Http\Controllers\CcrChecklistController@scrubberAction')->middleware('auth')->name('CcrChecklist.scrubber');
Route::delete('CcrChecklist/scrubber/{id}', 'App\Http\Controllers\CcrChecklistController@removeScrubberEvent')->where('id', '[0-9]+')->middleware('auth')->name('CcrChecklist.scrubber.remove');
Route::get('CcrChecklist/sites', 'App\Http\Controllers\CcrChecklistController@sites')->middleware('auth')->name('CcrChecklist.sites');
Route::post('CcrChecklist', 'App\Http\Controllers\CcrChecklistController@store')->middleware('auth')->name('CcrChecklist.store');
Route::get('CcrChecklist/{id}', 'App\Http\Controllers\CcrChecklistController@show')->where('id', '[0-9]+')->middleware('auth')->name('CcrChecklist.show');
Route::get('CcrChecklist/{id}/pdf', 'App\Http\Controllers\CcrChecklistController@pdf')->where('id', '[0-9]+')->middleware('auth')->name('CcrChecklist.pdf');

// Saving GF Low/High + setpoint and custom gas mixes needs a real profile
// to save them to - 'guest' alone would silently write to the shared guest
// account (Pablo, 2026-09-18).
Route::middleware(['auth', 'not_guest'])->group(function () {
    Route::post('DecoPlanner/preferences', 'App\Http\Controllers\NDLController@saveDecoPreferences')->name('DecoPlanner.savePreferences');
    Route::post('DecoPlanner/gases', 'App\Http\Controllers\NDLController@saveDiveGas')->name('DecoPlanner.saveGas');
    Route::delete('DecoPlanner/gases/{id}', 'App\Http\Controllers\NDLController@deleteDiveGas')->name('DecoPlanner.deleteGas');
    Route::post('DecoPlanner/plans', 'App\Http\Controllers\NDLController@saveDecoPlan')->name('DecoPlanner.savePlan');
    Route::get('DecoPlanner/plans', 'App\Http\Controllers\NDLController@listDecoPlans')->name('DecoPlanner.listPlans');
    Route::delete('DecoPlanner/plans/{id}', 'App\Http\Controllers\NDLController@deleteDecoPlan')->name('DecoPlanner.deletePlan');
});

// Accepts the clean slug form ("key-largo"); anything else (the old
// %20-encoded "key largo", mixed case, ...) 301s to the slug so there's
// one canonical URL per location instead of two indexable variants (SEO
// audit, 2026-09-28, finding #4).
Route::get('Weather/{location}', function (string $location) {
    $slug = \Illuminate\Support\Str::slug($location);
    if ($slug !== $location) {
        return redirect('/Weather/' . $slug, 301);
    }
    return app(\App\Http\Controllers\WeatherController::class)->show(request(), str_replace('-', ' ', $location));
})->middleware('guest');
Route::get('Weather/', 'App\Http\Controllers\WeatherController@show')->middleware('guest')->name('Weather');
// The separate Argentina forecast retired in release 10: /Weather now serves
// every location in weatherlocations, Argentina included, and it is the better
// page. These URLs are indexed and were linked from the drawer for a year, so
// they redirect rather than 404. The metric and imperial variants fold into the
// same place; units are a setting to add back, see docs/roadmap.md.
$weatherRedirect = fn ($location = 'mar del plata') => redirect(route('Weather') . '/' . \Illuminate\Support\Str::slug($location), 301);
Route::get('WeatherAR/{location?}', $weatherRedirect)->name('WeatherAR');
Route::get('WeatherARImperial/{location?}', $weatherRedirect)->name('WeatherARImperial');
Route::get('WeatherARMetric/{location?}', $weatherRedirect)->name('WeatherARMetric');

// Themed calendars render the trip finder with a type preset; open to guests like the board itself.
Route::get('CalendarT/{tripType}/{date}', 'App\Http\Controllers\CalendarTController@show')->middleware('guest');
Route::get('CalendarT/{tripType}', 'App\Http\Controllers\CalendarTController@show')->middleware('guest');
Route::get('CalendarT/', 'App\Http\Controllers\CalendarTController@show')->middleware('guest')->name('CalendarT');
Route::get('CalendarShark/{date}', 'App\Http\Controllers\CalendarTController@showShark')->middleware('guest');
Route::get('CalendarShark/', 'App\Http\Controllers\CalendarTController@showShark')->middleware('guest')->name('CalendarShark');
Route::get('CalendarLobster/{date}', 'App\Http\Controllers\CalendarTController@showLobster')->middleware('guest');
Route::get('CalendarLobster/', 'App\Http\Controllers\CalendarTController@showLobster')->middleware('guest')->name('CalendarLobster');
Route::get('CalendarWreck/{date}', 'App\Http\Controllers\CalendarTController@showWreck')->middleware('guest');
Route::get('CalendarWreck/', 'App\Http\Controllers\CalendarTController@showWreck')->middleware('guest')->name('CalendarWreck');

/* Special routes for Hydrotherapy integration */
// Hydrotherapy renders in an iframe on the client's own site. Its controller and
// view are frozen and deliberately live apart from the other calendars so nothing
// here can change them by accident. See HydrotherapyCalendarController.
Route::get('CalendarHydrotherapy/{date}', 'App\Http\Controllers\HydrotherapyCalendarController@show')->middleware('guest');
Route::get('CalendarHydrotherapy/', 'App\Http\Controllers\HydrotherapyCalendarController@show')->middleware('guest')->name('CalendarHydrotherapy');

Route::get('MyCalendar/{date}', 'App\Http\Controllers\EventController@show')->middleware('guest');
Route::get('MyCalendar/', 'App\Http\Controllers\EventController@show')->middleware('guest')->name('MyCalendar');

Route::get('TripDetails/{tripId}', 'App\Http\Controllers\TripDetailsController@show')->middleware('guest')->name('TripDetails');
Route::get('AddEventToCalendar/{tripId}', 'App\Http\Controllers\EventController@addEventToCalendar')->middleware('auth')->name('AddEventToCalendar');
Route::get('SetEventBook/{tripId}', 'App\Http\Controllers\EventController@setEventBook')->middleware('auth')->name('SetEventBook');
Route::get('SetEventWaiverSigned/{tripId}', 'App\Http\Controllers\EventController@setEventWaiverSigned')->middleware('auth')->name('SetEventWaiverSigned');
Route::get('RemoveFromCalendar/{tripId}', 'App\Http\Controllers\EventController@removeFromCalendar')->middleware('auth')->name('RemoveFromCalendar');
Route::get('ConfirmTripBooked/{tripId}', 'App\Http\Controllers\EventController@confirmBooked')->middleware('auth')->name('ConfirmTripBooked');

Route::get('Operators/', 'App\Http\Controllers\OperatorController@show')->middleware('guest')->name('Operators');
Route::get('Waivers', 'App\Http\Controllers\OperatorController@getWaivers')->middleware('guest')->name('Waivers');
Route::get('w/{operator}', 'App\Http\Controllers\OperatorController@redirectToWaiver')->name('waiver.redirect');
Route::post('chat/send', 'App\Http\Controllers\ChatWidgetController@send')->name('chat.send');
Route::get('ToggleFav/{id}', 'App\Http\Controllers\OperatorController@toggleFav')->middleware('auth')->name('ToggleFav');

Route::get('OperatorDetails/{id}', 'App\Http\Controllers\OperatorController@show')->middleware('guest')->name('OperatorDetails');

/*
 * Shop portal, shop admins and home shop (Zach, 2026-11-13).
 * Controllers: ShopPortalController, ShopAccessAdminController,
 * OperatorInviteController, HomeShopController.
 */
// What a shop's QR code points at. Open to everyone, throttled.
Route::get('go/{code}', 'App\Http\Controllers\HomeShopController@scan')->middleware(['guest', 'throttle:60,1'])->where('code', '[A-Za-z0-9]{6,12}')->name('go');

// "No more emails like this", from the footer of a shop invite email. Signed
// per shop, so it cannot be made up for another one.
Route::get('shop-email/o/{invite}.gif', 'App\Http\Controllers\ShopOutreachController@opened')->whereNumber('invite')->middleware(['signed', 'throttle:120,1'])->name('shop-outreach.opened');
Route::get('shop-email/stop/{operator}', 'App\Http\Controllers\ShopOutreachController@optOut')->whereNumber('operator')->middleware(['signed', 'throttle:20,1'])->name('shop-outreach.stop');

// The invite link we send a shop. Opening it grants nothing; Accept does.
Route::get('operator-invite/{token}', 'App\Http\Controllers\OperatorInviteController@show')->middleware(['guest', 'throttle:30,1'])->name('operator-invite.show');
Route::post('operator-invite/{token}/accept', 'App\Http\Controllers\OperatorInviteController@accept')->middleware(['auth', 'not_guest', 'throttle:10,1'])->name('operator-invite.accept');
Route::post('operator-invite-dismiss', 'App\Http\Controllers\OperatorInviteController@dismiss')->name('operator-invite.dismiss');

// A scan waiting on a signed in member (PendingShopLinks sends them here).
Route::get('home-shop/offer', 'App\Http\Controllers\HomeShopController@offer')->middleware(['auth', 'not_guest'])->name('home-shop.offer');

// home.shop is HomeShop::allows: the listed accounts, shop admins, and divers
// credited to a shop's QR code.
Route::middleware(['auth', 'not_guest', 'home.shop'])->group(function () {
    Route::get('home-shop', 'App\Http\Controllers\HomeShopController@index')->name('home-shop');
    Route::post('home-shop/offer', 'App\Http\Controllers\HomeShopController@answer')->name('home-shop.answer');
    Route::post('home-shop/set', 'App\Http\Controllers\HomeShopController@set')->name('home-shop.set');
    Route::post('home-shop/remove', 'App\Http\Controllers\HomeShopController@remove')->name('home-shop.remove');
});

// "Is this your shop?" It files a request; a platform admin decides.
Route::middleware(['auth', 'not_guest', 'early:operator_portal'])->group(function () {
    Route::get('claim-shop/{operator}', 'App\Http\Controllers\HomeShopController@claimForm')->whereNumber('operator')->name('shop-claim.form');
    Route::post('claim-shop/{operator}', 'App\Http\Controllers\HomeShopController@claim')->whereNumber('operator')->middleware('throttle:5,1')->name('shop-claim.store');
});

// The portal. operator.admin answers 404 to anyone without a grant.
Route::middleware(['auth', 'not_guest', 'operator.admin'])->prefix('operator-admin')->group(function () {
    Route::get('/', 'App\Http\Controllers\ShopPortalController@switcher')->name('shop-portal');
    Route::get('{operator}', 'App\Http\Controllers\ShopPortalController@overview')->whereNumber('operator')->name('shop-portal.overview');
    Route::get('{operator}/profile', 'App\Http\Controllers\ShopPortalController@profile')->whereNumber('operator')->name('shop-portal.profile');
    Route::post('{operator}/profile', 'App\Http\Controllers\ShopPortalController@saveProfile')->whereNumber('operator')->name('shop-portal.profile.save');
    Route::get('{operator}/locations', 'App\Http\Controllers\ShopPortalController@locations')->whereNumber('operator')->name('shop-portal.locations');
    Route::post('{operator}/locations', 'App\Http\Controllers\ShopPortalController@saveLocation')->whereNumber('operator')->name('shop-portal.locations.create');
    Route::post('{operator}/locations/{location}', 'App\Http\Controllers\ShopPortalController@saveLocation')->whereNumber(['operator', 'location'])->name('shop-portal.locations.update');
    Route::post('{operator}/locations/{location}/offerings', 'App\Http\Controllers\ShopPortalController@saveOffering')->whereNumber(['operator', 'location'])->name('shop-portal.offerings.create');
    Route::post('{operator}/locations/{location}/offerings/{offering}', 'App\Http\Controllers\ShopPortalController@saveOffering')->whereNumber(['operator', 'location', 'offering'])->name('shop-portal.offerings.update');
    Route::post('{operator}/locations/{location}/offerings/{offering}/remove', 'App\Http\Controllers\ShopPortalController@removeOffering')->whereNumber(['operator', 'location', 'offering'])->name('shop-portal.offerings.remove');
    Route::get('{operator}/prices', 'App\Http\Controllers\ShopPortalController@prices')->whereNumber('operator')->name('shop-portal.prices');
    Route::post('{operator}/trip-prices', 'App\Http\Controllers\ShopPortalController@saveTripPrices')->whereNumber('operator')->name('shop-portal.trip-prices.save');
    Route::post('{operator}/prices/confirm', 'App\Http\Controllers\ShopPortalController@confirmPrices')->whereNumber('operator')->name('shop-portal.prices.confirm');
    Route::get('{operator}/boats', 'App\Http\Controllers\ShopPortalController@boats')->whereNumber('operator')->name('shop-portal.boats');
    Route::post('{operator}/boats/{boat}', 'App\Http\Controllers\ShopPortalController@saveBoat')->whereNumber(['operator', 'boat'])->name('shop-portal.boats.save');
    Route::get('{operator}/insights', 'App\Http\Controllers\ShopPortalController@insights')->whereNumber('operator')->name('shop-portal.insights');
    Route::get('{operator}/codes', 'App\Http\Controllers\ShopPortalController@codes')->whereNumber('operator')->name('shop-portal.codes');
    Route::post('{operator}/codes', 'App\Http\Controllers\ShopPortalController@createCode')->whereNumber('operator')->name('shop-portal.codes.create');
    Route::post('{operator}/codes/{code}/toggle', 'App\Http\Controllers\ShopPortalController@toggleCode')->whereNumber(['operator', 'code'])->name('shop-portal.codes.toggle');
});

// Ours only: who manages which shop, invite links, requests to decide.
Route::middleware(['auth', 'admin'])->prefix('admin/shop-access')->group(function () {
    Route::get('/', 'App\Http\Controllers\ShopAccessAdminController@index')->name('shop-access.index');
    Route::get('users/search', 'App\Http\Controllers\ShopAccessAdminController@searchUsers')->name('shop-access.search');
    Route::post('grant', 'App\Http\Controllers\ShopAccessAdminController@grant')->name('shop-access.grant');
    Route::post('admins/{admin}/revoke', 'App\Http\Controllers\ShopAccessAdminController@revoke')->whereNumber('admin')->name('shop-access.revoke');
    Route::post('invites', 'App\Http\Controllers\ShopAccessAdminController@createInvite')->name('shop-access.invite');
    Route::post('invites/{invite}/revoke', 'App\Http\Controllers\ShopAccessAdminController@revokeInvite')->whereNumber('invite')->name('shop-access.invite.revoke');
    Route::post('claims/{claim}', 'App\Http\Controllers\ShopAccessAdminController@decideClaim')->whereNumber('claim')->name('shop-access.claim');
    // Email shops an invite to manage their page (ShopOutreachController).
    Route::get('outreach', 'App\Http\Controllers\ShopOutreachController@index')->name('shop-outreach');
    Route::post('outreach/draft', 'App\Http\Controllers\ShopOutreachController@saveDraft')->name('shop-outreach.draft');
    Route::post('outreach/test', 'App\Http\Controllers\ShopOutreachController@sendTest')->middleware('throttle:6,1')->name('shop-outreach.test');
    Route::post('outreach/send', 'App\Http\Controllers\ShopOutreachController@send')->middleware('throttle:3,1')->name('shop-outreach.send');
});


Route::get('BeachDiving', 'App\Http\Controllers\SiteController@showBeach')->middleware('guest')->name('BeachDiving');


Route::get('Messages', 'App\Http\Controllers\MessageController@show')->middleware('auth')->name('Messages');
Route::post('mark-as-read', 'App\Http\Controllers\MessageController@markAsRead')->middleware('auth')->name('mark-as-read');;
Route::get('messages/counts', 'App\Http\Controllers\MessageController@counts')->middleware('auth')->name('messages.counts');
Route::post('messages/mark-all-read', 'App\Http\Controllers\MessageController@markAllRead')->middleware('auth')->name('messages.markAllRead');
Route::post('messages/bulk-delete', 'App\Http\Controllers\MessageController@bulkDelete')->middleware('auth')->name('messages.bulkDelete');
Route::post('messages/restore', 'App\Http\Controllers\MessageController@restore')->middleware('auth')->name('messages.restore');
Route::post('messages/destroy', 'App\Http\Controllers\MessageController@destroyMessages')->middleware('auth')->name('messages.destroy');

Route::get('new-site/', 'App\Http\Controllers\SiteController@create')->middleware('auth')->name('new-site');
Route::post('new-site', 'App\Http\Controllers\SiteController@store')->middleware('auth')->name('new-site-store');

Route::get('new-site-uploadPics', 'App\Http\Controllers\SiteController@create')->middleware('auth')->name('new-site-uploadPics');
// Same name as the GET above would work fine at request-time (routing
// dispatches by URI+method, not by name) but breaks route:cache, which
// treats a shared name as a collision regardless of method - named
// distinctly so route('new-site-uploadPics') still resolves to the same
// URI either form needs (Pablo, 2026-10-05 route:cache fix).
Route::post('new-site-uploadPics', 'App\Http\Controllers\SiteController@updateMedia')->middleware('auth')->name('new-site-uploadPics.store');

Route::post('upload', 'App\Http\Controllers\SiteController@upload')->middleware('auth')->name('upload');

Route::post('new-site-updatePicsDesc', 'App\Http\Controllers\SiteController@updateDesc')->middleware('auth')->name('new-site-updatePicsDesc');

Route::post('update-site-pics', 'App\Http\Controllers\SiteController@updatePics')->middleware('auth')->name('update-site-pics');

Route::get('edit-site/{id}', 'App\Http\Controllers\SiteController@showAdmin')->middleware('auth')->name('edit-site');
Route::post('update-site', 'App\Http\Controllers\SiteController@update')->middleware('auth')->name('update-site');

Route::get('edit-site-pics/{id}', 'App\Http\Controllers\SiteController@showAdminPics')->middleware('auth')->name('edit-site-pics');
Route::post('edit-site-pics/{id}/hero', 'App\Http\Controllers\SiteController@setHeroPhoto')->middleware('auth')->name('site-hero-photo');


// Registered before SiteDetails/{id} below - that wildcard route would
// otherwise swallow this path first and try to look up a site literally
// named "map-pins" (SEO audit, 2026-09-28). The "nearby sites" map on
// every SiteDetails page fetches this instead of having the same
// ~370-site list baked into every page's HTML. Same JSON for every
// caller, so it's cached server-side and sent with a browser cache
// header - no auth/session needed either.
Route::get('SiteDetails/map-pins', 'App\Http\Controllers\SiteController@mapPins')->middleware('guest')->name('SiteDetails.mapPins');
Route::get('SiteDetails/{id}', 'App\Http\Controllers\SiteController@show')->middleware('guest');
Route::get('SiteDetails', 'App\Http\Controllers\SiteController@show')->middleware('guest')->name('SiteDetails');
Route::post('RateSite', 'App\Http\Controllers\SiteRatingController@new')->middleware('auth')->name('RateSite');
Route::post('RateOperator', 'App\Http\Controllers\OperatorRatingController@new')->middleware('auth')->name('RateOperator');
Route::post('UpdateVisited', 'App\Http\Controllers\SiteController@updateVisited')->middleware('auth')->name('UpdateVisited');
Route::get('UpdateWished/{siteId}', 'App\Http\Controllers\SiteController@updateWished')->middleware('auth')->name('UpdateWished');
Route::post('AddSiteReview/{siteId}', 'App\Http\Controllers\SiteController@addReview')->middleware('auth')->name('AddSiteReview');

// Diver-uploaded site pictures (Pablo, 2026-09-23) - upload/remove need a
// real account, not the guest shim SiteDetails itself uses.
Route::post('DiverPhotos/{siteId}', 'App\Http\Controllers\DiverPhotoController@store')->middleware('auth')->name('DiverPhotos.store');
Route::delete('DiverPhotos/{diverPhoto}', 'App\Http\Controllers\DiverPhotoController@destroy')->middleware('auth')->name('DiverPhotos.destroy');
// Divers' site videos (Pablo, 2026-10-20) - Cloudflare Stream, admin review like pictures.
Route::post('SiteVideos/{siteId}', 'App\Http\Controllers\SiteVideoController@store')->where('siteId', '[0-9]+')->middleware('auth')->name('SiteVideos.store');
Route::post('SiteVideos/{id}/uploaded', 'App\Http\Controllers\SiteVideoController@uploaded')->where('id', '[0-9]+')->middleware('auth')->name('SiteVideos.uploaded');
Route::delete('SiteVideos/{id}', 'App\Http\Controllers\SiteVideoController@destroy')->where('id', '[0-9]+')->middleware('auth')->name('SiteVideos.destroy');

// Post-dive feedback wizard (Pablo, 2026-10-04) - reached via a bare token
// link (WhatsApp/SMS/email), deliberately NOT behind 'auth': the token
// itself is the authorization, same pattern as the newsletter unsubscribe
// link - see App\Http\Controllers\DiveFeedbackController's class comment.
Route::get('dive-feedback/{token}', 'App\Http\Controllers\DiveFeedbackController@show')->name('DiveFeedback.show');
Route::post('dive-feedback/{token}/conditions', 'App\Http\Controllers\DiveFeedbackController@submitConditions')->name('DiveFeedback.conditions');
Route::post('dive-feedback/{token}/photos', 'App\Http\Controllers\DiveFeedbackController@uploadPhoto')->name('DiveFeedback.photos');
Route::post('dive-feedback/{token}/photos/remind-later', 'App\Http\Controllers\DiveFeedbackController@requestPhotoReminder')->name('DiveFeedback.photos.remindLater');
Route::post('dive-feedback/{token}/site-rating', 'App\Http\Controllers\DiveFeedbackController@submitSiteRating')->name('DiveFeedback.siteRating');
Route::post('dive-feedback/{token}/site-review', 'App\Http\Controllers\DiveFeedbackController@submitSiteReview')->name('DiveFeedback.siteReview');
Route::post('dive-feedback/{token}/operator-rating', 'App\Http\Controllers\DiveFeedbackController@submitOperatorRating')->name('DiveFeedback.operatorRating');
Route::get('dive-feedback/{token}/google-review', 'App\Http\Controllers\DiveFeedbackController@googleReview')->middleware('throttle:20,1')->name('DiveFeedback.googleReview');
Route::post('dive-feedback/{token}/finish', 'App\Http\Controllers\DiveFeedbackController@finish')->name('DiveFeedback.finish');

Route::get('DiveSites', 'App\Http\Controllers\SiteController@showTopRated')->middleware('guest')->name('DiveSites');

// Blog (2026-09-17): visual design pass only, mock content in
// BlogController - see its docblock. SEO content marketing, so public/
// indexable like every other content page, hence 'guest' not 'auth'.
Route::get('Blog', 'App\Http\Controllers\BlogController@index')->middleware('guest')->name('Blog');

// Creator/Admin authoring (2026-09-18) - declared before Blog/{slug} below,
// which would otherwise swallow /Blog/manage as slug="manage". Policy
// checks happen inside BlogAdminController (App\Policies\PostPolicy);
// 'auth' here just keeps guests out entirely.
Route::middleware('auth')->group(function () {
    Route::get('Blog/manage', 'App\Http\Controllers\BlogAdminController@index')->name('Blog.manage.index');
    Route::get('Blog/manage/create', 'App\Http\Controllers\BlogAdminController@create')->name('Blog.manage.create');
    Route::post('Blog/manage', 'App\Http\Controllers\BlogAdminController@store')->name('Blog.manage.store');
    Route::get('Blog/manage/search-sites', 'App\Http\Controllers\BlogAdminController@searchSites')->name('Blog.manage.searchSites');
    // Renders the public article template from whatever is currently in the
    // form - including unsaved edits - without touching the database, so a
    // Creator can check how a draft will look before publishing (Pablo,
    // 2026-09-18: "a preview of the article...opened in a temporary tab").
    Route::post('Blog/manage/preview', 'App\Http\Controllers\BlogAdminController@preview')->name('Blog.manage.preview');
    Route::get('Blog/manage/{post}/edit', 'App\Http\Controllers\BlogAdminController@edit')->name('Blog.manage.edit');
    Route::put('Blog/manage/{post}', 'App\Http\Controllers\BlogAdminController@update')->name('Blog.manage.update');
    Route::delete('Blog/manage/{post}', 'App\Http\Controllers\BlogAdminController@destroy')->name('Blog.manage.destroy');
    // Review queue (2026-10-29): an Admin publishes or sends back a Creator's submitted article.
    Route::post('Blog/manage/{post}/approve', 'App\Http\Controllers\BlogAdminController@approve')->name('Blog.manage.approve');
    Route::post('Blog/manage/{post}/send-back', 'App\Http\Controllers\BlogAdminController@sendBack')->name('Blog.manage.sendBack');
    // Generates a signed, expiring link to a SAVED draft (or published)
    // post, for handing to an outside reviewer who has no Divers Hub login
    // (Pablo, 2026-10-04). See BlogController::previewSigned() below.
    Route::get('Blog/manage/{post}/preview-link', 'App\Http\Controllers\BlogAdminController@previewLink')->name('Blog.manage.previewLink');
});

// On-demand newsletter composer (2026-09-21) - reaches every subscribed
// user at once, so 'admin' (role_id == 1) rather than the Blog's
// Creator/Admin split.
Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('Newsletter/manage', 'App\Http\Controllers\NewsletterAdminController@index')->name('Newsletter.manage.index');
    Route::get('Newsletter/manage/create', 'App\Http\Controllers\NewsletterAdminController@create')->name('Newsletter.manage.create');
    Route::post('Newsletter/manage', 'App\Http\Controllers\NewsletterAdminController@store')->name('Newsletter.manage.store');
    Route::get('Newsletter/manage/{issue}/edit', 'App\Http\Controllers\NewsletterAdminController@edit')->name('Newsletter.manage.edit');
    Route::put('Newsletter/manage/{issue}', 'App\Http\Controllers\NewsletterAdminController@update')->name('Newsletter.manage.update');
    Route::delete('Newsletter/manage/{issue}', 'App\Http\Controllers\NewsletterAdminController@destroy')->name('Newsletter.manage.destroy');
    Route::get('Newsletter/manage/{issue}/preview', 'App\Http\Controllers\NewsletterAdminController@preview')->name('Newsletter.manage.preview');
    Route::post('Newsletter/manage/{issue}/send-test', 'App\Http\Controllers\NewsletterAdminController@sendTest')->name('Newsletter.manage.sendTest');
    Route::post('Newsletter/manage/{issue}/send', 'App\Http\Controllers\NewsletterAdminController@send')->name('Newsletter.manage.send');
    Route::post('Newsletter/manage/{issue}/schedule', 'App\Http\Controllers\NewsletterAdminController@schedule')->name('Newsletter.manage.schedule');
    Route::post('Newsletter/manage/{issue}/unschedule', 'App\Http\Controllers\NewsletterAdminController@unschedule')->name('Newsletter.manage.unschedule');
    Route::post('Newsletter/manage/generate-conditions', 'App\Http\Controllers\NewsletterAdminController@generateConditions')->name('Newsletter.manage.generateConditions');
});

Route::get('Blog/{slug}', 'App\Http\Controllers\BlogController@show')->middleware('guest')->name('Blog.show');
// Shareable draft preview (Pablo, 2026-10-04) - the signature (not 'auth')
// is the authorization, so an outside reviewer with no Divers Hub login
// can open it; see BlogAdminController::previewLink() for how the link is
// generated and BlogController::previewSigned() for the status-agnostic
// lookup.
Route::get('Blog/{slug}/preview-signed', 'App\Http\Controllers\BlogController@previewSigned')->middleware('signed')->name('Blog.previewSigned');
// Redesign W4: Search and Map became views of the Dive Sites explorer. Both
// pages were noindex, so the 301s cost nothing. Listed in docs/seo/redirect-map.md.
// The POST is the navbar search form; SiteController::searchSites searches
// name/aka, wreck data, description, history and operator names, and skips
// straight to the site when only one could possibly be meant (2026-09-11).
Route::get('DiveSitesSearch', fn () => redirect()->route('DiveSites', request()->query(), 301))->name('DiveSitesSearch');
Route::post('DiveSitesSearch', 'App\Http\Controllers\SiteController@searchSites')->middleware('guest')->name('DiveSitesSearch.post');
Route::get('DiveSitesMap', fn () => redirect()->route('DiveSites', ['view' => 'map'] + request()->query(), 301))->name('DiveSitesMap');
// "Show me all sites" was a plain table of the catalog; the explorer sorted A to Z is that list. Noindex before, so a 301 costs nothing.
Route::get('DiveSitesAll', fn () => redirect()->route('DiveSites', ['sort' => 'name'] + request()->query(), 301))->name('DiveSitesAll');
Route::get('DiveSitesAdmin', 'App\Http\Controllers\SiteController@showAllAdmin')->middleware('auth')->name('DiveSitesAdmin');

// Picture Management admin console (Pablo, 2026-09-23) - approve/reject
// diver-uploaded site pictures, and a history to remove any of them later.
Route::get('DiverPhotos-Admin', 'App\Http\Controllers\DiverPhotoAdminController@index')->middleware('auth')->name('DiverPhotos.manage.index');
// Species pictures review lives in Picture Management, not the logbook (Pablo, 2026-10-18).
Route::get('DiverPhotos-Admin/species', 'App\Http\Controllers\SpeciesController@photoReview')->middleware('auth')->name('Species.photoReview');
Route::post('DiverPhotos-Admin/species/{uuid}/decide', 'App\Http\Controllers\SpeciesController@photoDecide')->middleware('auth')->name('Species.photoDecide');
Route::post('DiverPhotos-Admin/species/{uuid}/flip', 'App\Http\Controllers\SpeciesController@photoFlip')->middleware('auth')->name('Species.photoFlip');
Route::get('DiverPhotos-Admin/videos', 'App\Http\Controllers\SiteVideoAdminController@index')->middleware('auth')->name('SiteVideos.manage.index');
Route::post('DiverPhotos-Admin/videos/{video}/approve', 'App\Http\Controllers\SiteVideoAdminController@approve')->middleware('auth')->name('SiteVideos.manage.approve');
Route::post('DiverPhotos-Admin/videos/{video}/reject', 'App\Http\Controllers\SiteVideoAdminController@reject')->middleware('auth')->name('SiteVideos.manage.reject');
Route::delete('DiverPhotos-Admin/videos/{video}', 'App\Http\Controllers\SiteVideoAdminController@destroy')->middleware('auth')->name('SiteVideos.manage.destroy');
Route::post('DiverPhotos-Admin/{photo}/approve', 'App\Http\Controllers\DiverPhotoAdminController@approve')->middleware('auth')->name('DiverPhotos.manage.approve');
Route::post('DiverPhotos-Admin/{photo}/reject', 'App\Http\Controllers\DiverPhotoAdminController@reject')->middleware('auth')->name('DiverPhotos.manage.reject');
Route::delete('DiverPhotos-Admin/{photo}', 'App\Http\Controllers\DiverPhotoAdminController@destroy')->middleware('auth')->name('DiverPhotos.manage.destroy');
Route::post('Calculate-ndl', 'App\Http\Controllers\NDLController@calculateNDL')->middleware('guest')->name('Calculate-ndl');
Route::post('calculateDecoProfile', 'App\Http\Controllers\NDLController@calculateDecoProfile')->middleware('guest')->name('calculateDecoProfile');

Route::get('WreckSites', 'App\Http\Controllers\SiteController@showWrecks')->middleware('guest')->name('WreckSites');



Route::get('overview', 'App\Http\Controllers\UserController@getProfile')->middleware('auth')->name('overview');
// Delete my account (Pablo, 2026-10-19; App Store 5.1.1(v)) - the apps link here.
Route::get('account/delete', [App\Http\Controllers\AccountDeletionController::class, 'show'])->middleware('auth')->name('account.delete');
Route::delete('account/delete', [App\Http\Controllers\AccountDeletionController::class, 'destroy'])->middleware('auth')->name('account.delete.confirm');
// Same name as the GET above would work fine at request-time (routing
// dispatches by URI+method, not by name) but breaks route:cache, which
// treats a shared name as a collision regardless of method - named
// distinctly so route('overview') still resolves to the same URI either
// form needs (Pablo, 2026-10-05 route:cache fix).
Route::post('overview', 'App\Http\Controllers\UserController@updateProfile')->middleware('auth')->name('overview.update');
// Own endpoint, not folded into the above (Pablo, 2026-09-24) - see
// UserController::updateNavSlots()'s docblock for why.
Route::post('overview/nav-slots', 'App\Http\Controllers\UserController@updateNavSlots')->middleware('auth')->name('overview.navSlots');
Route::post('upload-profile-pic', 'App\Http\Controllers\UserController@updateProfilePic')->middleware('auth')->name('upload-profile-pic');
Route::post('use-google-picture', 'App\Http\Controllers\UserController@useGooglePicture')->middleware('auth')->name('use-google-picture');

// Diver logbook (Pablo, 2026-10-14) - see LogbookController's docblock for
// what's phase 1 vs. docs/roadmap.md #9's deferred phases.
// 'logbook' = registered members only, no guest accounts (LogbookGate).
Route::get('Logbook', 'App\Http\Controllers\LogbookController@index')->middleware(['auth', 'logbook'])->name('Logbook');
Route::get('Logbook/{id}', 'App\Http\Controllers\LogbookController@show')->where('id', '[0-9]+')->middleware(['auth', 'logbook'])->name('DiveDetails');
Route::delete('Logbook/{id}', 'App\Http\Controllers\LogbookController@destroy')->where('id', '[0-9]+')->middleware(['auth', 'logbook'])->name('DiveDetails.destroy');
// Logbook phase 2 (2026-10-16): manual entry, merge, settings + wipe,
// print, import wizard, the diver's own sites. Static paths before Logbook/{id}.
Route::middleware(['auth', 'logbook'])->group(function () {
    Route::get('Logbook/new', 'App\Http\Controllers\LogbookController@create')->name('Logbook.create');
    Route::post('Logbook', 'App\Http\Controllers\LogbookController@store')->name('Logbook.store');
    Route::get('Logbook/{id}/edit', 'App\Http\Controllers\LogbookController@edit')->where('id', '[0-9]+')->name('DiveDetails.edit');
    Route::put('Logbook/{id}', 'App\Http\Controllers\LogbookController@update')->where('id', '[0-9]+')->name('DiveDetails.update');
    Route::post('Logbook/{id}/merge', 'App\Http\Controllers\LogbookController@merge')->where('id', '[0-9]+')->name('DiveDetails.merge');
    Route::get('Logbook/{id}/print', 'App\Http\Controllers\LogbookPrintController@show')->where('id', '[0-9]+')->name('DiveDetails.print');
    Route::get('Logbook/settings', 'App\Http\Controllers\LogbookController@settings')->name('Logbook.settings');
    Route::delete('Logbook/settings/all', 'App\Http\Controllers\LogbookController@destroyAll')->name('Logbook.destroyAll');
    Route::post('Logbook/settings/auto-merge', 'App\\Http\\Controllers\\LogbookController@updateAutoMerge')->name('Logbook.autoMerge');
    Route::post('Logbook/duplicates/combine-all', 'App\\Http\\Controllers\\LogbookController@combineAll')->name('Logbook.combineAll');
    Route::get('Logbook/duplicates', 'App\Http\Controllers\LogbookController@duplicates')->name('Logbook.duplicates');
    Route::post('Logbook/{id}/computers/{log}/main', 'App\Http\Controllers\LogbookController@computerMain')->where(['id' => '[0-9]+', 'log' => '[0-9]+'])->name('Logbook.computerMain');
    Route::post('Logbook/{id}/computers/{log}/detach', 'App\Http\Controllers\LogbookController@computerDetach')->where(['id' => '[0-9]+', 'log' => '[0-9]+'])->name('Logbook.computerDetach');
    Route::post('Logbook/{id}/combine/{other}', 'App\Http\Controllers\LogbookController@combine')->where(['id' => '[0-9]+', 'other' => '[0-9]+'])->name('Logbook.combine');
    Route::post('Logbook/{id}/not-same/{other}', 'App\\Http\\Controllers\\LogbookController@dismissPair')->where(['id' => '[0-9]+', 'other' => '[0-9]+'])->name('Logbook.dismissPair');
    Route::post('Logbook/{id}/same-dive/dismiss', 'App\Http\Controllers\LogbookController@dismissSameDive')->where('id', '[0-9]+')->name('Logbook.sameDiveDismiss');
    Route::get('Logbook/import', 'App\Http\Controllers\LogbookImportController@index')->name('Logbook.import.index');
    Route::post('Logbook/import', 'App\Http\Controllers\LogbookImportController@upload')->name('Logbook.import.upload');
    Route::post('Logbook/import/chunk', 'App\Http\Controllers\LogbookImportController@chunk')->name('Logbook.import.chunk');
    Route::get('Logbook/import/{import}', 'App\Http\Controllers\LogbookImportController@review')->where('import', '[0-9]+')->name('Logbook.import.review');
    Route::post('Logbook/import/{import}/decisions', 'App\Http\Controllers\LogbookImportController@decisions')->where('import', '[0-9]+')->name('Logbook.import.decisions');
    Route::get('Logbook/import/{import}/sites', 'App\Http\Controllers\LogbookImportController@sites')->where('import', '[0-9]+')->name('Logbook.import.sites');
    Route::post('Logbook/import/{import}/sites', 'App\Http\Controllers\LogbookImportController@saveSites')->where('import', '[0-9]+')->name('Logbook.import.saveSites');
    Route::get('Logbook/import/{import}/run', 'App\Http\Controllers\LogbookImportController@progress')->where('import', '[0-9]+')->name('Logbook.import.progress');
    Route::post('Logbook/import/{import}/run', 'App\Http\Controllers\LogbookImportController@run')->where('import', '[0-9]+')->name('Logbook.import.run');
    Route::delete('Logbook/import/{import}', 'App\Http\Controllers\LogbookImportController@cancel')->where('import', '[0-9]+')->name('Logbook.import.cancel');
    Route::get('Logbook/sites', 'App\Http\Controllers\UserSiteController@index')->name('Logbook.sites.index');
    Route::get('Logbook/sites/new', 'App\Http\Controllers\UserSiteController@create')->name('Logbook.sites.create');
    Route::post('Logbook/sites', 'App\Http\Controllers\UserSiteController@store')->name('Logbook.sites.store');
    Route::get('Logbook/sites/{id}/edit', 'App\Http\Controllers\UserSiteController@edit')->where('id', '[0-9]+')->name('Logbook.sites.edit');
    Route::put('Logbook/sites/{id}', 'App\Http\Controllers\UserSiteController@update')->where('id', '[0-9]+')->name('Logbook.sites.update');
    Route::delete('Logbook/sites/{id}', 'App\Http\Controllers\UserSiteController@destroy')->where('id', '[0-9]+')->name('Logbook.sites.destroy');
    // Site journal (Pablo, 2026-10-17): your dives, photos, species per site.
    Route::get('Logbook/journal', 'App\Http\Controllers\SiteJournalController@index')->name('SiteJournal.index');
    Route::get('Logbook/journal/{kind}/{id}', 'App\Http\Controllers\SiteJournalController@show')->where(['kind' => 'site|mine', 'id' => '[0-9]+'])->name('SiteJournal.show');
    // Dive photos (Pablo, 2026-10-17) - private, owner-only files.
    Route::post('Logbook/{id}/photos', 'App\Http\Controllers\DivePhotoController@store')->where('id', '[0-9]+')->name('DivePhotos.store');
    Route::post('Logbook/{id}/photos/order', 'App\Http\Controllers\DivePhotoController@reorder')->where('id', '[0-9]+')->name('DivePhotos.reorder');
    Route::patch('Logbook/photos/{uuid}', 'App\Http\Controllers\DivePhotoController@update')->name('DivePhotos.update');
    Route::delete('Logbook/photos/{uuid}', 'App\Http\Controllers\DivePhotoController@destroy')->name('DivePhotos.destroy');
    Route::post('Logbook/photos/{uuid}/share', 'App\Http\Controllers\DivePhotoController@share')->name('DivePhotos.share');
    Route::get('Logbook/photos/{uuid}/{size}', 'App\Http\Controllers\DivePhotoController@file')->where('size', 'web|thumb')->name('DivePhotos.file');
    // Dive videos (Pablo, 2026-10-20) - on Cloudflare Stream, owner-only playback.
    Route::post('Logbook/{id}/videos', 'App\Http\Controllers\DiveVideoController@store')->where('id', '[0-9]+')->middleware('early:videos')->name('DiveVideos.store');
    Route::get('Logbook/videos/{uuid}', 'App\Http\Controllers\DiveVideoController@show')->name('DiveVideos.show');
    Route::post('Logbook/videos/{uuid}/uploaded', 'App\Http\Controllers\DiveVideoController@uploaded')->name('DiveVideos.uploaded');
    Route::patch('Logbook/videos/{uuid}', 'App\Http\Controllers\DiveVideoController@update')->name('DiveVideos.update');
    Route::delete('Logbook/videos/{uuid}', 'App\Http\Controllers\DiveVideoController@destroy')->name('DiveVideos.destroy');
    Route::post('Logbook/videos/{uuid}/share', 'App\Http\Controllers\DiveVideoController@share')->name('DiveVideos.share');
});
// Equipment (Pablo, 2026-10-17) - early access, Pablo only for now.
Route::middleware(['auth', 'logbook', 'early:equipment'])->group(function () {
    Route::get('Logbook/equipment', 'App\Http\Controllers\EquipmentController@index')->name('Equipment.index');
    Route::get('Logbook/equipment/new', 'App\Http\Controllers\EquipmentController@create')->name('Equipment.create');
    Route::post('Logbook/equipment', 'App\Http\Controllers\EquipmentController@store')->name('Equipment.store');
    Route::post('Logbook/equipment/suggested', 'App\Http\Controllers\EquipmentController@addSuggested')->name('Equipment.addSuggested');
    Route::get('Logbook/equipment/configs/new', 'App\Http\Controllers\EquipmentController@configCreate')->name('Equipment.configCreate');
    Route::post('Logbook/equipment/configs', 'App\Http\Controllers\EquipmentController@configStore')->name('Equipment.configStore');
    Route::get('Logbook/equipment/configs/{uuid}/edit', 'App\Http\Controllers\EquipmentController@configEdit')->name('Equipment.configEdit');
    Route::put('Logbook/equipment/configs/{uuid}', 'App\Http\Controllers\EquipmentController@configUpdate')->name('Equipment.configUpdate');
    Route::delete('Logbook/equipment/configs/{uuid}', 'App\Http\Controllers\EquipmentController@configDestroy')->name('Equipment.configDestroy');
    Route::get('Logbook/equipment/{uuid}', 'App\Http\Controllers\EquipmentController@show')->name('Equipment.show');
    Route::get('Logbook/equipment/{uuid}/edit', 'App\Http\Controllers\EquipmentController@edit')->name('Equipment.edit');
    Route::get('Logbook/equipment/{uuid}/photo', 'App\Http\Controllers\EquipmentController@photo')->name('Equipment.photo');
    Route::post('Logbook/equipment/{uuid}/photo', 'App\Http\Controllers\EquipmentController@photoUpload')->name('Equipment.photoUpload');
    Route::put('Logbook/equipment/{uuid}', 'App\Http\Controllers\EquipmentController@update')->name('Equipment.update');
    Route::delete('Logbook/equipment/{uuid}', 'App\Http\Controllers\EquipmentController@destroy')->name('Equipment.destroy');
    Route::post('Logbook/{id}/equipment', 'App\Http\Controllers\EquipmentController@diveAdd')->where('id', '[0-9]+')->name('DiveEquipment.add');
    Route::delete('Logbook/{id}/equipment/{uuid}', 'App\Http\Controllers\EquipmentController@diveRemove')->where('id', '[0-9]+')->name('DiveEquipment.remove');
});
// Marine life (Pablo, 2026-10-17) - early access, Pablo only for now.
Route::middleware(['auth', 'logbook', 'early:species'])->group(function () {
    Route::get('Logbook/species', 'App\Http\Controllers\SpeciesController@index')->name('Species.index');
    Route::get('Logbook/species/new', 'App\Http\Controllers\SpeciesController@create')->name('Species.create');
    Route::post('Logbook/species', 'App\Http\Controllers\SpeciesController@store')->name('Species.store');
    Route::get('Logbook/species/{uuid}', 'App\Http\Controllers\SpeciesController@show')->name('Species.show');
    Route::get('Logbook/species/{uuid}/edit', 'App\Http\Controllers\SpeciesController@edit')->name('Species.edit');
    Route::put('Logbook/species/{uuid}', 'App\Http\Controllers\SpeciesController@update')->name('Species.update');
    Route::delete('Logbook/species/{uuid}', 'App\Http\Controllers\SpeciesController@destroy')->name('Species.destroy');
    Route::post('Logbook/{id}/species', 'App\Http\Controllers\DiveSpeciesController@tagDive')->where('id', '[0-9]+')->name('DiveSpecies.tag');
    Route::delete('Logbook/{id}/species/{uuid}', 'App\Http\Controllers\DiveSpeciesController@untagDive')->where('id', '[0-9]+')->name('DiveSpecies.untag');
    Route::post('Logbook/photos/{photo}/species', 'App\Http\Controllers\DiveSpeciesController@tagPhoto')->name('PhotoSpecies.tag');
    Route::delete('Logbook/photos/{photo}/species/{uuid}', 'App\Http\Controllers\DiveSpeciesController@untagPhoto')->name('PhotoSpecies.untag');
    Route::post('Logbook/photos/{photo}/identify', 'App\Http\Controllers\DiveSpeciesController@identify')->middleware('throttle:20,1')->name('PhotoSpecies.identify');
    Route::post('Logbook/settings/share-sightings', 'App\Http\Controllers\DiveSpeciesController@shareSightings')->name('Species.shareSightings');
});
Route::post('Logbook/{id}/conditions', 'App\Http\Controllers\LogbookController@updateConditions')->where('id', '[0-9]+')->middleware(['auth', 'logbook'])->name('DiveDetails.updateConditions');
Route::get('Logbook/users/search', 'App\Http\Controllers\LogbookController@searchUsers')->middleware(['auth', 'logbook'])->name('Logbook.searchUsers');

// Upload codes for the native dive-computer uploader apps (Pablo, 2026-10-14)
// - see UploadTokenController's docblock for why this is self-service
// token generation rather than a login screen inside the app itself.
Route::get('upload-tokens', 'App\Http\Controllers\UploadTokenController@index')->middleware(['auth', 'logbook'])->name('UploadTokens');
Route::post('upload-tokens', 'App\Http\Controllers\UploadTokenController@store')->middleware(['auth', 'logbook'])->name('UploadTokens.store');
Route::delete('upload-tokens/{id}', 'App\Http\Controllers\UploadTokenController@destroy')->middleware(['auth', 'logbook'])->name('UploadTokens.destroy');
Route::post('profile/verify-phone', 'App\Http\Controllers\UserController@verifyPhone')->middleware('auth')->name('profile.verifyPhone');
Route::post('profile/resend-phone-code', 'App\Http\Controllers\UserController@resendPhoneCode')->middleware('auth')->name('profile.resendPhoneCode');

//Route::get('dashboard', [DashboardController::class, 'index'])->middleware('auth')->name('dashboard');
Route::get('dashboard', [DashboardController::class, 'index'])->middleware('auth')->name('dashboard');
Route::get('MyDashboard', 'App\Http\Controllers\MyDashboardController@showDashboard')->middleware('auth')->name('MyDashboard');
// Welcome wizard: first visit profile walk through (level, places, operators, photo). Members only.
Route::get('welcome', 'App\Http\Controllers\OnboardingController@show')->middleware('auth')->name('welcome');
Route::post('welcome', 'App\Http\Controllers\OnboardingController@save')->middleware('auth')->name('welcome.save');
Route::post('welcome/skip', 'App\Http\Controllers\OnboardingController@skip')->middleware('auth')->name('welcome.skip');

Route::get('AboutUs', function () {
	$SEO = [
		"title" => "About Us | Divers Hub",
		"desc" => "Divers Hub is built by South Florida divers to make planning your next dive easy: real trip schedules, dive sites and planning tools in one place.",
		"canonical" => route("AboutUs"),
	];
	return view('pages.Contact', compact('SEO'));
})->name('AboutUs');

Route::get('sign-up', [RegisterController::class, 'create'])->middleware('guest')->name('register');
Route::post('sign-up', [RegisterController::class, 'store'])->middleware('guest');

// No 'guest' (= AuthenticateAsGuest) middleware on these four routes on
// purpose (Pablo, 2026-09-24: "when I sign-out...try to sign in again...it
// usually sends me to the sign in page and I need to type the user and pwd
// again"). That middleware silently Auth::loginUsingId()'s the shared guest
// account whenever the visitor isn't authenticated, which migrates the
// session (new id + new CSRF token) as a side effect - happening mid-flow
// right as someone loads or submits the sign-in/sign-out forms, it could
// invalidate the token a just-rendered form had already embedded before the
// next submission reached the server, bouncing the login with a stale-CSRF
// 419 that looked like "it didn't take, try again."
Route::get('sign-in', [SessionsController::class, 'create'])->name('login');

// App sign-in (Pablo, 2026-10-15) - see AppAuthController's docblock.
// 'auth' (not 'guest') deliberately: this route's whole job is to run
// AFTER authentication, bouncing an unauthenticated visit through the
// normal sign-in page and back here first.
Route::get('app/login', [App\Http\Controllers\AppAuthController::class, 'login'])->middleware(['auth', 'logbook'])->name('AppLogin');
Route::post('sign-in', [SessionsController::class, 'store']);

// "Sign in with Divers Hub" on Topside booking pages (docs/app-api/TOPSIDE-SIGNIN.md).
// 404 until TOPSIDE_SIGNIN_* are set. 'topside.signin' also does the work of 'auth'
// (see TopsideSignInGate for why): ':authorize' checks and holds Topside's signed
// address, then sends a signed-out visitor to sign in and back.
Route::middleware(['throttle:20,1', 'topside.signin:authorize', 'logbook'])
    ->get('topside/authorize', [App\Http\Controllers\TopsideSignInController::class, 'show'])->name('TopsideSignIn.authorize');
Route::middleware(['throttle:20,1', 'topside.signin', 'logbook'])->group(function () {
    Route::post('topside/authorize', [App\Http\Controllers\TopsideSignInController::class, 'decide'])->name('TopsideSignIn.decide');
    Route::post('topside/authorize/switch', [App\Http\Controllers\TopsideSignInController::class, 'switchUser'])->name('TopsideSignIn.switch');
});

Route::post('sign-out', [SessionsController::class, 'destroy'])->name('logout');
// Guest to sign up in one hop. Guests are logged in as the shared guest user, so
// this logs them out first, then redirects to the register page. Every
// "Create account" link should point here rather than at sign-out.
Route::get('create-account', [SessionsController::class, 'createAccount'])->name('create-account');
// "I already have an account" from the guest prompt: drops the shared guest session, then sign in.
Route::get('sign-in-fresh', [SessionsController::class, 'signInFresh'])->name('sign-in-fresh');
Route::get('sign-out', [SessionsController::class, 'create']);

Route::post('verify', [SessionsController::class, 'show'])->middleware('guest');
Route::post('reset-password', [SessionsController::class, 'update'])->middleware('guest')->name('password.update');

Route::get('verify', function () {
	return view('sessions.password.verify');
})->middleware('guest')->name('verify');

Route::get('reset-password/{token}', function ($token) {
	return view('sessions.password.reset', ['token' => $token]);
})->middleware('guest')->name('password.reset');

Route::get('user-profile', [UserController::class, 'index'])->middleware('auth')->name('user-profile');
Route::post('user-profile', [UserController::class, 'update'])->middleware('auth')->name('user.update');
Route::post('user-profile/password', [UserController::class, 'passwordUpdate'])->middleware('auth')->name('password.change');
// "Connected devices" card on the profile - revoke an app sign-in / upload
// token. Plain 'auth' (not the logbook gate): disconnecting is always the
// owner's right.
Route::delete('overview/devices/{id}', 'App\Http\Controllers\UploadTokenController@disconnect')->where('id', '[0-9]+')->middleware('auth')->name('profile.devices.disconnect');
Route::get('MyVisitedSites', 'App\Http\Controllers\SiteController@getMyVisitedSites')->middleware('auth')->name('MyVisitedSites');
Route::post('UpdateAllVisited', 'App\Http\Controllers\SiteController@updateAllVisitedSites')->middleware('auth')->name('UpdateAllVisited');

// Calendar feed routes (UPDATED 2026-08-16)
Route::post('MyCalendar/regenerate-token', 'App\Http\Controllers\EventController@regenerateToken')->middleware('auth')->name('MyCalendar.regenerateToken');
// Registered BEFORE the token-based feed below, with a `where()` restricting
// {type} to these 5 literal values - real calendar_token values are 48 hex
// chars (bin2hex(random_bytes(24))), so there's no real collision risk, but
// registration order still matters: an unconstrained {token} route would
// otherwise swallow every "calendar/feed/*.ics" request first, since both
// routes share the identical URI shape (Pablo, 2026-10-13: calendar
// subscribe feeds for the 5 themed calendars).
Route::get('calendar/feed/{type}.ics', 'App\Http\Controllers\CalendarTController@feed')
    ->where('type', 'rec|tec|wreck|shark|lobster')
    ->name('CalendarT.feed');
Route::get('calendar/feed/{token}.ics', 'App\Http\Controllers\EventController@feed')->name('MyCalendar.feed');


Route::get('roles', [RolesController::class, 'index'])->middleware('auth')->name('roles');
Route::post('roles/{id}', [RolesController::class, 'destroy'])->middleware('auth')->name('delete.role');
Route::get('new-role', [RolesController::class, 'create'])->middleware('auth')->name('add.role');
Route::post('new-role', [RolesController::class, 'store'])->middleware('auth');
Route::post('edit-role/{id}', [RolesController::class, 'update'])->middleware('auth');
Route::get('edit-role/{id}', [RolesController::class, 'edit'])->middleware('auth')->name('edit.role');


Route::get('category', [CategoryController::class, 'index'])->middleware('auth')->name('category');
Route::post('category/{id}', [CategoryController::class, 'destroy'])->middleware('auth')->name('delete.category');
Route::get('new-category', [CategoryController::class, 'create'])->middleware('auth')->name('add.category');
Route::post('new-category', [CategoryController::class, 'store'])->middleware('auth');
Route::post('edit-category/{id}', [CategoryController::class, 'update'])->middleware('auth');
Route::get('edit-category/{id}', [CategoryController::class, 'edit'])->middleware('auth')->name('edit.category');


Route::get('tag',[TagController::class, 'index'])->middleware('auth')->name('tag');
Route::post('tag/{id}', [TagController::class, 'destroy'])->middleware('auth')->name('delete.tag');
Route::get('new-tag', [TagController::class, 'create'])->middleware('auth')->name('add.tag');
Route::post('new-tag', [TagController::class, 'store'])->middleware('auth');
Route::post('edit-tag/{id}', [TagController::class, 'update'])->middleware('auth');
Route::get('edit-tag/{id}', [TagController::class, 'edit'])->middleware('auth')->name('edit.tag');

Route::get('items', [ItemsController::class, 'index'])->middleware('auth')->name('items');
Route::get('new-item', [ItemsController::class, 'create'])->middleware('auth')->name('add.item');
Route::post('new-item',[ItemsController::class, 'store'])->middleware('auth');
Route::get('edit-item/{id}',[ItemsController::class, 'edit'])->middleware('auth')->name('edit.item');
Route::post('edit-item/{id}',[ItemsController::class, 'update'])->middleware('auth');
Route::post('items/{id}', [ItemsController::class, 'destroy'])->middleware('auth')->name('delete.item');

Route::get('/refresh-captcha', function () {
    return response()->json(['captcha' => asset('captcha/flat')]);
});


Route::group(['middleware' => 'auth'], function () {
	Route::get('charts', function () {
		return view('pages.charts');
	})->name('charts');

	Route::get('notifications', function () {
		return view('pages.notifications');
	})->name('notifications');

	Route::get('pricing-page', function () {
		return view('pages.pricing-page');
	})->name('pricing-page');

    Route::get('rtl', function () {
		return view('pages.rtl');
	})->name('rtl');

	Route::get('sweet-alerts', function () {
		return view('pages.sweet-alerts');
	})->name('sweet-alerts');

	Route::get('widgets', function () {
		return view('pages.widgets');
	})->name('widgets');

	Route::get('vr-default', function () {
		return view('pages.vr.vr-default');
	})->name('vr-default');

	Route::get('vr-info', function () {
		return view("pages.vr.vr-info");
	})->name('vr-info');

	Route::get('new-user', function () {
		return view('pages.users.new-user');
	})->name('new-user');

    Route::get('reports', function () {
		return view('pages.users.reports');
	})->name('reports');

    Route::get('general', function () {
		return view('pages.projects.general');
	})->name('general');

	Route::get('new-project', function () {
		return view('pages.projects.new-project');
	})->name('new-project');

	Route::get('timeline', function () {
		return view('pages.projects.timeline');
	})->name('timeline');

	#Route::get('overview', function () {
	#	return view('pages.profile.overview');
	#})->name('overview');

	Route::get('projects', function () {
		return view("pages.profile.projects");
	})->name('projects');

	Route::get('billing', function () {
		return view('pages.account.billing');
	})->name('billing');

    Route::get('invoice', function () {
		return view('pages.account.invoice');
	})->name('invoice');

    Route::get('security', function () {
		return view('pages.account.security');
	})->name('security');

	Route::get('settings', function () {
		return view('pages.account.settings');
	})->name('settings');

	Route::get('referral', function () {
		return view('ecommerce.referral');
	})->name('referral');

	Route::get('details', function () {
		return view('ecommerce.orders.details');
	})->name('details');

	Route::get('list', function () {
		return view("ecommerce.orders.list");
	})->name('list');

	Route::get('edit-product', function () {
		return view('ecommerce.products.edit-product');
	})->name('edit-product');

    Route::get('new-product', function () {
		return view('ecommerce.products.new-product');
	})->name('new-product');

    Route::get('product-page', function () {
		return view('ecommerce.products.product-page');
	})->name('product-page');

    Route::get('products-list', function () {
		return view('ecommerce.products.products-list');
	})->name('products-list');

	Route::get('automotive', function () {
		return view('dashboard.automotive');
	})->name('automotive');

	Route::get('discover', function () {
		return view('dashboard.discover');
	})->name('discover');

	Route::get('sales', function () {
		return view('dashboard.sales');
	})->name('sales');

	Route::get('smart-home', function () {
		return view("dashboard.smart-home");
	})->name('smart-home');

	Route::get('404', function () {
		return view('errors.404');
	})->name('404');

    Route::get('500', function () {
		return view('errors.500');
	})->name('500');

    Route::get('basic-lock', function () {
		return view('authentication.lock.basic');
	})->name('basic-lock');

    Route::get('cover-lock', function () {
		return view('authentication.lock.cover');
	})->name('cover-lock');

    Route::get('illustration-lock', function () {
		return view('authentication.lock.illustration');
	})->name('illustration-lock');

    Route::get('basic-reset', function () {
		return view('authentication.reset.basic');
	})->name('basic-reset');

    Route::get('cover-reset', function () {
		return view('authentication.reset.cover');
	})->name('cover-reset');

    Route::get('illustration-reset', function () {
		return view('authentication.reset.illustration');
	})->name('illustration-reset');

    Route::get('basic-sign-in', function () {
		return view('authentication.sign-in.basic');
	})->name('basic-sign-in');

    Route::get('cover-sign-in', function () {
		return view('authentication.sign-in.cover');
	})->name('cover-sign-in');

    Route::get('illustration-sign-in', function () {
		return view('authentication.sign-in.illustration');
	})->name('illustration-sign-in');

    Route::get('basic-sign-up', function () {
		return view('authentication.sign-up.basic');
	})->name('basic-sign-up');

    Route::get('cover-sign-up', function () {
		return view('authentication.sign-up.cover');
	})->name('cover-sign-up');

    Route::get('illustration-sign-up', function () {
		return view('authentication.sign-up.illustration');
	})->name('illustration-sign-up');

    Route::get('basic-verification', function () {
		return view('authentication.verification.basic');
	})->name('basic-verification');

    Route::get('cover-verification', function () {
		return view('authentication.verification.cover');
	})->name('cover-verification');

    Route::get('illustration-verification', function () {
		return view('authentication.verification.illustration');
	})->name('illustration-verification');

    Route::get('calendar', function () {
		return view('applications.calendar');
	})->name('calendar');

    Route::get('crm', function () {
		return view('applications.crm');
	})->name('crm');

    Route::get('datatables', function () {
		return view('applications.datatables');
	})->name('datatables');

    Route::get('kanban', function () {
		return view('applications.kanban');
	})->name('kanban');

    Route::get('stats', function () {
		return view('applications.stats');
	})->name('stats');

    Route::get('wizard', function () {
		return view('applications.wizard');
	})->name('wizard');
});

/* Diving Groups */
Route::get('Groups/{group}/feed/{token}.ics', 'App\Http\Controllers\GroupController@feed')->name('Groups.feed');

// Public directory + a public group's own page both need to be reachable by
// an anonymous visitor (and Google) - 'guest' auto-logs-in the shared Guest
// account for anyone not already signed in, same pattern Trips/DiveSites/
// SiteDetails already use, rather than leaving auth()->user() null (Pablo,
// 2026-10-09: "we need to make sure that the public diving groups are
// indexed by google"). Group::show() itself still gates a PRIVATE group
// behind real membership - only is_public groups get a real page here.
// Groups/create has to be registered before the Groups/{group} wildcard
// below it, or GET Groups/create matches {group}="create" first (Laravel
// matches routes in registration order) - GroupController@show('create')
// then 404s via firstOrFail() since no group has that slug, instead of
// ever reaching the create form (Pablo, 2026-10-10: a real regression
// from adding the Groups/{group} wildcard here for the public directory -
// "when trying to create a new group I get a 404").
Route::get('Groups/create', 'App\Http\Controllers\GroupController@create')->middleware(['auth', 'not_guest'])->name('Groups.create');

Route::get('Groups', 'App\Http\Controllers\GroupController@publicDirectory')->middleware('guest')->name('Groups.public');
Route::get('Groups/{group}', 'App\Http\Controllers\GroupController@show')->middleware('guest')->name('Groups.show');

Route::middleware(['auth', 'not_guest'])->group(function () {
	Route::get('MyGroups', 'App\Http\Controllers\GroupController@myGroups')->name('MyGroups');
	Route::post('Groups', 'App\Http\Controllers\GroupController@store')->name('Groups.store');
	Route::get('Groups/public/search', 'App\Http\Controllers\GroupController@searchPublic')->name('Groups.public.search');
	Route::post('Groups/{group}/join', 'App\Http\Controllers\GroupController@joinPublic')->name('Groups.joinPublic');

	Route::post('push/subscribe', 'App\Http\Controllers\PushSubscriptionController@store')->name('push.subscribe');
	Route::post('push/unsubscribe', 'App\Http\Controllers\PushSubscriptionController@destroy')->name('push.unsubscribe');
	// These endpoints are only ever called via fetch(), never navigated to -
	// but some standalone-PWA browsers (notably iOS Safari on resume) can
	// replay an in-flight POST as a top-level GET, which would otherwise
	// 405 the user to a crash screen. Bounce a stray GET home instead.
	Route::get('push/subscribe', fn () => redirect()->route('MyDashboard'));
	Route::get('push/unsubscribe', fn () => redirect()->route('MyDashboard'));

	Route::post('Groups/invites/{member}/accept', 'App\Http\Controllers\GroupInviteController@accept')->name('Groups.invites.accept');
	Route::post('Groups/invites/{member}/decline', 'App\Http\Controllers\GroupInviteController@decline')->name('Groups.invites.decline');

	Route::post('Groups/dives/{dive}/join', 'App\Http\Controllers\GroupDiveController@join')->name('Groups.dives.join');
	Route::post('Groups/dives/{dive}/leave', 'App\Http\Controllers\GroupDiveController@leave')->name('Groups.dives.leave');
	Route::delete('Groups/dives/{dive}', 'App\Http\Controllers\GroupDiveController@destroy')->name('Groups.dives.destroy');

	Route::post('Groups/{group}/members/{member}/remove', 'App\Http\Controllers\GroupController@removeMember')->name('Groups.removeMember');
	Route::post('Groups/{group}/mute', 'App\Http\Controllers\GroupController@toggleMute')->name('Groups.toggleMute');
	Route::post('Groups/{group}/delete', 'App\Http\Controllers\GroupController@destroy')->name('Groups.destroy');
	Route::post('Groups/{group}/upload-image', 'App\Http\Controllers\GroupController@uploadImage')->name('Groups.uploadImage');
	Route::post('Groups/{group}/calling-card', 'App\Http\Controllers\GroupController@setCallingCard')->name('Groups.callingCard');
	Route::get('Groups/{group}/invite/search', 'App\Http\Controllers\GroupInviteController@search')->name('Groups.invite.search');
	Route::post('Groups/{group}/invite', 'App\Http\Controllers\GroupInviteController@invite')->name('Groups.invite');
	Route::post('Groups/{group}/invite-by-email', 'App\Http\Controllers\GroupInviteController@inviteByEmail')->name('Groups.invite.byEmail');
	Route::post('Groups/{group}/dives', 'App\Http\Controllers\GroupDiveController@store')->name('Groups.dives.store');
	Route::post('Groups/{group}/dives/custom', 'App\Http\Controllers\GroupDiveController@storeCustom')->name('Groups.dives.storeCustom');
	Route::post('Groups/{group}/messages', 'App\Http\Controllers\GroupMessageController@store')->name('Groups.messages.store');
	Route::get('Groups/{group}/messages/poll', 'App\Http\Controllers\GroupMessageController@poll')->name('Groups.messages.poll');
	Route::post('Groups/{group}/messages/{message}/react', 'App\Http\Controllers\GroupMessageController@react')->name('Groups.messages.react');
	// Chat videos + the photos & videos gallery (Pablo, 2026-10-20) - GroupMediaController.
	Route::post('Groups/{group}/videos', 'App\Http\Controllers\GroupMediaController@storeVideo')->name('Groups.videos.store');
	Route::post('Groups/{group}/videos/{id}/uploaded', 'App\Http\Controllers\GroupMediaController@videoUploaded')->where('id', '[0-9]+')->name('Groups.videos.uploaded');
	Route::get('Groups/{group}/videos/{id}', 'App\Http\Controllers\GroupMediaController@videoStatus')->where('id', '[0-9]+')->name('Groups.videos.status');
	Route::get('Groups/{group}/media', 'App\Http\Controllers\GroupMediaController@index')->name('Groups.media.index');
	Route::delete('Groups/{group}/media/{kind}/{id}', 'App\Http\Controllers\GroupMediaController@destroy')->where(['kind' => 'photo|video', 'id' => '[0-9]+'])->name('Groups.media.destroy');
	Route::post('Groups/{group}/settings', 'App\Http\Controllers\GroupController@updateSettings')->name('Groups.updateSettings');
	Route::post('Groups/{group}/auto-add-rule', 'App\Http\Controllers\GroupAutoAddRuleController@update')->name('Groups.autoAddRule.update');
	Route::post('Groups/{group}/info', 'App\Http\Controllers\GroupController@updateInfo')->name('Groups.updateInfo');
	Route::get('Groups/{group}/sites/search', 'App\Http\Controllers\GroupController@searchSites')->name('Groups.sites.search');

	Route::get('Groups/{group}/facebook/connect', 'App\Http\Controllers\GroupFacebookController@connect')->name('Groups.facebook.connect');
	Route::get('login/facebook/callback', 'App\Http\Controllers\GroupFacebookController@callback')->name('Groups.facebook.callback');
	Route::post('Groups/{group}/facebook/pick-page', 'App\Http\Controllers\GroupFacebookController@pickPage')->name('Groups.facebook.pickPage');
	Route::post('Groups/{group}/facebook/auto-post', 'App\Http\Controllers\GroupFacebookController@toggleAutoPost')->name('Groups.facebook.toggleAutoPost');
	Route::post('Groups/{group}/facebook/disconnect', 'App\Http\Controllers\GroupFacebookController@disconnect')->name('Groups.facebook.disconnect');
});