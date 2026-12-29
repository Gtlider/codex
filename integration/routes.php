<?php
// Mount before any catch-all route. The host app must provide its own admin auth and CSRF protection.
use App\Controllers\AdminLogsDashController;
use App\Controllers\AnalyticsController;
$router->get('/admin/logsdash', [AdminLogsDashController::class, 'index']);
$router->get('/admin/logsdash/campaigns/create', [AdminLogsDashController::class, 'createCampaign']);
$router->post('/admin/logsdash/campaigns/store', [AdminLogsDashController::class, 'storeCampaign']);
$router->get('/admin/logsdash/campaigns/edit', [AdminLogsDashController::class, 'editCampaign']);
$router->post('/admin/logsdash/campaigns/update', [AdminLogsDashController::class, 'updateCampaign']);
$router->post('/admin/logsdash/campaigns/delete', [AdminLogsDashController::class, 'deleteCampaign']);
$router->post('/analytics/event', [AnalyticsController::class, 'event']);
$router->get('/analytics/campaign-context', [AnalyticsController::class, 'campaignContext']);
$router->get('/r/{code}', [AnalyticsController::class, 'redirect']);
