<?php

$router->get('/', function () use ($router) {
    return $router->app->version();
});

$router->get('/athletes', 'AthleteController@getAthletes');
$router->get('/athlete/{id}', 'AthleteController@getAthlete');
$router->post('/athlete', 'AthleteController@createAthlete');
$router->patch('/athlete/{id}', 'AthleteController@updateAthlete');
$router->patch('/athletes/{id}', 'AthleteController@updateAthlete'); // TEMP FIX AS FE POINTING TO WRONG ONE
$router->delete('/athlete/{id}', 'AthleteController@deleteAthlete');
$router->get('/athleteIdvCheck', 'AthleteController@athleteIdvCheck');

$router->get('/athletes/awards', 'AwardController@getAthleteAwards');

$router->get('/awardclaim/{id}/{uniqueToken}', 'AwardClaimController@getClaim');
$router->post('/awardclaim/{id}/race', 'AwardClaimController@submitClaimRace');

$router->group([
    'middleware' => 'auth',
    'prefix' => 'awardclaim',
], function ($router) {
    $router->post('toggleverified/{id}', 'AwardClaimController@toggleVerified');
    $router->post('archive/{id}', 'AwardClaimController@archive');
    $router->post('delete/{id}', 'AwardClaimController@delete');
    $router->get('', 'AwardClaimController@getAll');
    $router->patch('{id}', 'AwardClaimController@update');
    $router->post('', 'AwardClaimController@submitClaim');
});

$router->group(['middleware' => 'auth', 'prefix' => 'membership'], function ($router) {
    $router->get('{firstName}/{lastName}/{dateOfBirth}', 'MembershipController@checkNameDob');
    $router->get('{urn}', 'MembershipController@responseCheckUrn');
});

$router->group(['middleware' => 'auth', 'prefix' => 'clubs'], function ($router) {
    $router->get('', 'MembershipController@getClubs');
    $router->get('{clubId}/members', 'MembershipController@getClubMembers');
});

$router->get('storeClubMembers', 'MembershipController@storeClubMembers');

$router->get('/awards', 'AwardController@getAwards');

$router->post('/checkout', 'CheckoutController@createSession');

$router->get('/events', 'EventController@getEvents');

$router->get('/logs', 'LogsController@getLogs');

// Payments hold members' emails and dates of birth: signed-in admins only.
$router->get('/payments', ['middleware' => 'auth', 'uses' => 'PaymentsController@getPayments']);
$router->get('/payments/fetch', ['middleware' => 'auth', 'uses' => 'FetchPaymentsController@fetchPaymentsRequest']);

$router->post('/tools/commands/{command}', ['middleware' => 'auth', 'uses' => 'ToolsController@run']);

$router->group(['prefix' => 'fetch'], function ($router) {
    $router->get('athletes', 'FetchAthletesController@queueAllFetchAthletes');
    $router->get('athlete/{athleteId}', 'FetchAthletesController@fetchAthlete');
    $router->get('performances/{athleteId}', 'FetchPerformancesController@fetchPerformances');
    $router->get('performances', 'FetchPerformancesController@queueAllFetchPerformances');
    $router->get('rankings/{athleteId}', 'FetchRankingsController@fetchRankings');
    $router->get('rankings', 'FetchRankingsController@queueAllFetchRankings');
    $router->get('updatepersonalbests', 'FetchPerformancesController@updatePersonalBests');
});

$router->group(['middleware' => 'auth', 'prefix' => 'registrations'], function ($router) {
    $router->get('', 'RegistrationController@getAll');
    $router->delete('', 'RegistrationController@delete');
    $router->get('queue', 'RegistrationController@queueAllRegistrations');
    $router->get('createregistrationsfrommemberships', 'RegistrationController@createRegistrationsFromMemberships');
});

$router->get('/magicmile', 'MagicMileController@getAll');
$router->get('/magicmile/syncmagicmile', 'MagicMileController@syncMagicMileResults');

$router->group([
    'middleware' => 'auth',
    'prefix' => 'magicmile',
], function ($router) {
    $router->post('', 'MagicMileController@store');
    $router->delete('{id}', 'MagicMileController@delete');
});

$router->group(['prefix' => 'meetings'], function ($router) {
    $router->get('', 'MeetingController@getMeetings');
    $router->get('{id}', 'MeetingController@getMeetingById');
});

$router->get('/members/totals', 'AthleteController@getMembershipTotals');
$router->get('/members/leaguemembers', 'MembershipController@getRegisteredMembers');

$router->group(['prefix' => 'parkrun'], function ($router) {
    $router->get('alphabet', 'ParkrunController@getParkrunAlphabet');
    $router->get('tourists', 'ParkrunController@getParkrunTourists');
});

$router->group(['prefix' => 'performances'], function ($router) {
    $router->get('', 'PerformanceController@getPerformances');
    $router->get('{id}', 'PerformanceController@getPerformance');
});

$router->get('/rankings/{athleteId}', 'RankingController@getRankingsByAthlete');
$router->get('/rankings/{athleteId}/{year}', 'RankingController@getRankingsByAthlete');

$router->group(['prefix' => 'records'], function ($router) {
    $router->get('', 'RecordsController@getRecords');
    $router->post('query', 'RecordsController@queryRecord');
});

$router->get('/standards', 'StandardController@getStandards');
$router->get('/standards/{gender}', 'StandardController@getStandardsByGender');
$router->get('/standards/{gender}/{category}', 'StandardController@getStandardsByCategory');

$router->get('/test', 'TestController@test');

$router->get('/uka', 'ScraperController@fetchMembers');

// Members' app (Flutter). Contract: ../mobile/docs/api-contract.md
// Phase 5: answers a reminder from its notification button. No sign-in: the notification's actionToken is the credential.
$router->post('app/notification-actions', ['middleware' => 'throttle:30,1', 'uses' => 'AppNotificationActionController@store']);

// Phase 6.5: a member's photo through a signed, versioned link (sig = HMAC of club|member|version), so image widgets need no token.
$router->get('app/clubs/{clubId}/members/{memberId}/photo', ['middleware' => 'throttle:120,1', 'uses' => 'AppMemberProfileController@photo']);

$router->group(['middleware' => 'auth', 'prefix' => 'app'], function ($router) {
    $router->get('me', 'AppMeController@getMe');
    $router->delete('account', 'AppAccountController@destroy'); // Phase 7b: delete my account (not club-scoped)
    $router->post('clubs/{clubId}/link', ['middleware' => 'club:optional', 'uses' => 'AppMembershipController@link']);
    $router->delete('clubs/{clubId}/link', ['middleware' => 'club:optional', 'uses' => 'AppMembershipController@unlink']);
    $router->get('clubs/{clubId}/profile', ['middleware' => 'club:required', 'uses' => 'AppMembershipController@profile']);

    // Phase 2: devices, club updates, notifications
    $router->post('devices', 'AppDeviceController@register');
    $router->delete('devices/{token:.+}', 'AppDeviceController@unregister'); // FCM tokens contain ':'

    $router->group(['middleware' => 'club:required', 'prefix' => 'clubs/{clubId}'], function ($router) {
        $router->get('posts', 'AppPostController@index');
        $router->post('posts', 'AppPostController@store');
        // D123: delivered / read receipts (members report their own, the committee reads them).
        $router->post('posts/receipts', 'AppPostReceiptController@report');
        $router->get('posts/{id}/receipts', 'AppPostReceiptController@show');

        // D126: comments on a club update (a Q&A thread under each post).
        $router->get('posts/{postId}/comments/messages', 'AppPostCommentController@index');
        $router->post('posts/{postId}/comments/messages', 'AppPostCommentController@store');
        $router->post('posts/{postId}/comments/messages/read', 'AppPostCommentController@markRead');
        $router->delete('posts/{postId}/comments/messages/{id}', 'AppPostCommentController@destroy');
        $router->put('posts/{postId}/comments/thread', 'AppPostCommentController@updateThread');
        $router->patch('posts/{id}', 'AppPostController@update');
        $router->delete('posts/{id}', 'AppPostController@destroy');

        $router->get('notifications', 'AppNotificationController@index');
        $router->post('notifications/read', 'AppNotificationController@markRead');
        $router->delete('notifications/{id}', 'AppNotificationController@destroy');
        $router->get('notification-preferences', 'AppNotificationController@preferences');
        $router->put('notification-preferences', 'AppNotificationController@updatePreferences');
        $router->get('notification-settings', 'AppNotificationSettingsController@show');
        $router->put('notification-settings', 'AppNotificationSettingsController@update');

        // Phase 3: club runs schedule
        $router->get('venues', 'AppVenueController@index');
        $router->post('venues', 'AppVenueController@store');
        $router->patch('venues/{id}', 'AppVenueController@update');
        $router->delete('venues/{id}', 'AppVenueController@destroy');

        // Phase 8: parkrun tourism and race events
        $router->get('event-locations', 'AppEventLocationController@index');
        $router->post('event-locations', 'AppEventLocationController@store');
        $router->patch('event-locations/{id}', 'AppEventLocationController@update');
        $router->delete('event-locations/{id}', 'AppEventLocationController@destroy');

        $router->get('series', 'AppSeriesController@index');
        $router->post('series', 'AppSeriesController@store');
        $router->patch('series/{id}', 'AppSeriesController@update');
        $router->delete('series/{id}', 'AppSeriesController@destroy');

        $router->get('sessions', 'AppSessionController@index');
        $router->post('sessions', 'AppSessionController@store');
        $router->patch('sessions/{id}', 'AppSessionController@update');
        $router->post('sessions/{id}/cancel', 'AppSessionController@cancel');
        $router->post('sessions/{id}/restore', 'AppSessionController@restore');
        $router->delete('sessions/{id}', 'AppSessionController@destroy');

        // Routes set for a run, which its groups may pick (D130)
        $router->post('sessions/{sessionId}/routes', 'AppSessionRouteController@store');
        $router->patch('routes/{id}', 'AppSessionRouteController@update');
        $router->delete('routes/{id}', 'AppSessionRouteController@destroy');

        // Phase 4: groups, leaders, attendance, preferences
        $router->post('sessions/{sessionId}/groups', 'AppGroupController@store');
        $router->patch('groups/{id}', 'AppGroupController@update');
        $router->delete('groups/{id}', 'AppGroupController@destroy');
        $router->post('groups/{id}/leaders', 'AppGroupController@join');
        $router->delete('groups/{id}/leaders/me', 'AppGroupController@withdraw');
        $router->delete('groups/{id}/leaders/{memberId}', 'AppGroupController@removeLeader'); // committee/admin remove a leader

        $router->put('sessions/{sessionId}/attendance', 'AppAttendanceController@update');
        $router->get('sessions/{sessionId}/attendance', 'AppAttendanceController@show');
        $router->get('sessions/{sessionId}/plan', 'AppAttendanceController@plan');

        $router->get('preferences', 'AppPreferenceController@show');
        $router->put('preferences', 'AppPreferenceController@update');

        // Runs I follow (D117): one mode per series for the feed and reminders
        $router->get('follows', 'AppFollowController@index');
        $router->put('follows', 'AppFollowController@updateMany');
        $router->put('follows/{seriesId}', 'AppFollowController@update');

        // Phase 6: group messaging
        $router->get('groups/{groupId}/messages', 'AppGroupMessageController@index');
        $router->get('groups/{groupId}/members', 'AppGroupMessageController@members');
        $router->post('groups/{groupId}/messages', 'AppGroupMessageController@store');
        $router->post('groups/{groupId}/messages/read', 'AppGroupMessageController@markRead');
        $router->delete('groups/{groupId}/messages/{id}', 'AppGroupMessageController@destroy');
        $router->put('groups/{groupId}/thread', 'AppGroupMessageController@updateThread');
        $router->get('threads', 'AppGroupMessageController@threads');

        // D125: the leaders thread of a run (committee, its leaders, people asked to lead).
        $router->get('sessions/{sessionId}/leaders-chat/messages', 'AppLeaderThreadController@index');
        $router->post('sessions/{sessionId}/leaders-chat/messages', 'AppLeaderThreadController@store');
        $router->post('sessions/{sessionId}/leaders-chat/messages/read', 'AppLeaderThreadController@markRead');
        $router->delete('sessions/{sessionId}/leaders-chat/messages/{id}', 'AppLeaderThreadController@destroy');
        $router->put('sessions/{sessionId}/leaders-chat/thread', 'AppLeaderThreadController@updateThread');
        $router->post('sessions/{sessionId}/leaders-chat/ask', 'AppLeaderThreadController@ask');
        $router->get('sessions/{sessionId}/leaders-chat/pool', 'AppLeaderThreadController@pool');

        $router->get('members', 'AppMemberController@index');
        $router->get('members/me/last-led', 'AppLastLedController@show');
        $router->patch('members/{memberId}/roles', 'AppMemberController@updateRoles');

        // Phase 6.5: member profile card (photo, bio, goals)
        $router->get('member-profile', 'AppMemberProfileController@show');
        $router->put('member-profile', 'AppMemberProfileController@update');
        $router->put('member-profile/photo', 'AppMemberProfileController@uploadPhoto');
        $router->post('member-profile/photo', 'AppMemberProfileController@uploadPhoto'); // same, for clients that cannot send a multipart PUT
        $router->delete('member-profile/photo', 'AppMemberProfileController@deletePhoto');
        $router->get('members/{memberId}/profile', 'AppMemberProfileController@memberProfile');
        $router->delete('members/{memberId}/profile', 'AppMemberProfileController@clearProfile');
        $router->get('member-cards', 'AppMemberProfileController@cards');

        // Report and block (Apple guideline 1.2)
        $router->get('blocks', 'AppSafetyController@index');
        $router->post('blocks', 'AppSafetyController@store');
        $router->delete('blocks/{memberId}', 'AppSafetyController@destroy');
        $router->post('reports', 'AppSafetyController@report');

        // Phase 9: club standards (BPJ scheme, not club-scoped data)
        $router->get('standards', 'AppStandardsController@index');

        // D143-D146: "Did you make it?", thanking leaders, achievements
        $router->put('sessions/{sessionId}/check-in', 'AppCheckInController@update');
        $router->get('check-ins', 'AppCheckInController@index');
        $router->post('sessions/{sessionId}/thanks', 'AppCheckInController@thank');
        $router->get('thanks', 'AppCheckInController@received');
        $router->get('achievements', 'AppAchievementController@index');
        $router->get('achievements/mine', 'AppAchievementController@mine');
        $router->post('achievements/mine', 'AppAchievementController@store');
        $router->post('achievements/mine/celebrated', 'AppAchievementController@celebrated');
        $router->delete('achievements/mine/{id}', 'AppAchievementController@destroy');
        $router->get('members/{memberId}/achievements', 'AppAchievementController@member');
    });
});

$router->group(['middleware' => 'auth', 'prefix' => 'user'], function ($router) {
    $router->get('', 'UserController@getUser');
    $router->put('', 'UserController@setUser');
    $router->get('/token', 'UserController@getToken');
});
