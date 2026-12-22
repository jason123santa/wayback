<?php
/**
 * AndroidAppSettings for the shipped 2016 Android shell (2.271.x).
 *
 * AndroidAppSettings.setAppSettingsJson parses this object once at startup.
 * Keep login on the API v1 path (the shipped shell has no mobileapi fallback),
 * disable optional analytics/ad/cookie-check side work, and keep the games tab
 * on the WebView page at /games.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

echo json_encode(array(
    'EnableLoginV2'                       => false,
    'EnableLoginFailureExactReason'       => false,
    'EnableLoginWriteOnSuccessOnly'       => false,
    'EnableCookieConsistencyChecks'       => false,
    'DisableCookieDomainTrimming'         => false,
    'UseNewWebGamesPage'                  => true,
    'EnableFacebookAuth'                  => false,
    'EnableRbxAnalytics'                  => false,
    'EnableRbxReportingManager'           => false,
    'EnableInfluxV2'                      => false,
    'EnableGoogleAnalyticsChange'         => false,
    'EnableAuthCookieAnalytics'           => false,
    'EnableInferredCrashReporting'        => false,
    'EnableWelcomeAnimation'              => false,
    'EnableSponsoredZoom'                 => false,
    'EnableShellLogoutOnWebViewLogout'    => false,
    'EnableSetWebViewBlankOnLogout'       => false,
    'EnableNeonBlocker'                   => false,
    'EnableValuePages'                    => false,
    'EnableGameStartFix'                  => true,
    'EnableRotationGestureFix'            => true,
    'EnableUtilsAlertFix'                 => false,
), JSON_UNESCAPED_SLASHES);
