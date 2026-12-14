<?php

declare(strict_types=1);

use Application\Actions\Homepage;
use Application\Actions\Admin\Api\Tables\ListTables as ApiListTables;
use Application\Actions\Admin\Api\Tables\CreateTable as ApiCreateTable;
use Application\Actions\Admin\Api\Tables\UpdateTable as ApiUpdateTable;
use Application\Actions\Admin\Api\Tables\DeleteTable as ApiDeleteTable;
use Application\Actions\Admin\Api\Tables\SortTables as ApiSortTables;
use Application\Actions\Admin\Api\Menus\ListMenus as ApiListMenus;
use Application\Actions\Admin\Api\Roles\CreateRole as ApiCreateRole;
use Application\Actions\Admin\Api\Roles\DeleteRole as ApiDeleteRole;
use Application\Actions\Admin\Api\Roles\UpdateRole as ApiUpdateRole;
use Application\Actions\Admin\Api\Permissions\SetPermissionRoles as ApiSetPermissionRoles;
use Application\Actions\Admin\Api\Languages\CreateLanguage as ApiCreateLanguage;
use Application\Actions\Admin\Api\Languages\DeleteLanguage as ApiDeleteLanguage;
use Application\Actions\Admin\Api\Languages\ListLanguages as ApiListLanguages;
use Application\Actions\Admin\Api\Languages\SetDefaultLanguage as ApiSetDefaultLanguage;
use Application\Actions\Admin\Api\Languages\UpdateLanguage as ApiUpdateLanguage;
use Application\Actions\Admin\Api\PrintQueue\CancelJob as ApiCancelPrintJob;
use Application\Actions\Admin\Api\PrintQueue\ClearPrinted as ApiClearPrintedJobs;
use Application\Actions\Admin\Api\PrintQueue\GetJob as ApiGetPrintJob;
use Application\Actions\Admin\Api\PrintQueue\ListJobs as ApiListPrintJobs;
use Application\Actions\Admin\Api\PrintQueue\MoveJob as ApiMovePrintJob;
use Application\Actions\Admin\Api\PrintQueue\PrintAgain as ApiPrintJobAgain;
use Application\Actions\Admin\Api\PrintQueue\RetryAllFailed as ApiRetryAllFailedPrintJobs;
use Application\Actions\Admin\Api\PrintQueue\RetryJob as ApiRetryPrintJob;
use Application\Actions\Admin\Api\Printers\CreatePrinter as ApiCreatePrinter;
use Application\Actions\Admin\Api\Printers\DeletePrinter as ApiDeletePrinter;
use Application\Actions\Admin\Api\Printers\DiscardJobs as ApiDiscardPrinterJobs;
use Application\Actions\Admin\Api\Printers\ListPrinters as ApiListPrinters;
use Application\Actions\Admin\Api\Printers\RetryJobs as ApiRetryPrinterJobs;
use Application\Actions\Admin\Api\Printers\TestPrinter as ApiTestPrinter;
use Application\Actions\Admin\Api\Printers\UpdatePrinter as ApiUpdatePrinter;
use Application\Actions\Admin\Api\Reports\ListReport as ApiListReport;
use Application\Actions\Admin\Api\Attendance\DeleteEntry as ApiDeleteAttendanceEntry;
use Application\Actions\Admin\Api\Attendance\EditEntry as ApiEditAttendanceEntry;
use Application\Actions\Admin\Api\Attendance\ListAttendance as ApiListAttendance;
use Application\Actions\Admin\Api\Orders\DeleteOrder as ApiDeleteOrder;
use Application\Actions\Admin\Api\Orders\ListData as ApiListOrders;
use Application\Actions\Admin\Api\Orders\ShowOrder as ApiShowOrder;
use Application\Actions\Admin\Api\ShoppingLists\ListData as ApiListShoppingLists;
use Application\Actions\Admin\Api\ShoppingLists\ShowList as ApiShowShoppingList;
use Application\Actions\Admin\Api\Predict\ExcludeDay as ApiExcludePredictDay;
use Application\Actions\Admin\Api\Predict\IncludeDay as ApiIncludePredictDay;
use Application\Actions\Admin\Api\Predict\ListData as ApiListPredict;
use Application\Actions\Admin\Api\Rota\CopyWeek as ApiCopyRotaWeek;
use Application\Actions\Admin\Api\Rota\CreateShift as ApiCreateRotaShift;
use Application\Actions\Admin\Api\Rota\DeleteShift as ApiDeleteRotaShift;
use Application\Actions\Admin\Api\Rota\ListData as ApiListRota;
use Application\Actions\Admin\Api\Rota\UpdateShift as ApiUpdateRotaShift;
use Application\Actions\Admin\Api\Timesheets\AddEntry as ApiAddTimesheetEntry;
use Application\Actions\Admin\Api\Timesheets\DeleteEntry as ApiDeleteTimesheetEntry;
use Application\Actions\Admin\Api\Timesheets\EditEntry as ApiEditTimesheetEntry;
use Application\Actions\Admin\Api\Timesheets\ListTimesheet as ApiListTimesheet;
use Application\Actions\Admin\Api\Strings\ListStrings as ApiListStrings;
use Application\Actions\Admin\Api\Strings\SetTranslation as ApiSetTranslation;
use Application\Actions\Admin\Api\Staff\CreatePerson as ApiCreatePerson;
use Application\Actions\Admin\Api\Staff\DeletePerson as ApiDeletePerson;
use Application\Actions\Admin\Api\Staff\ListStaff as ApiListStaff;
use Application\Actions\Admin\Api\Staff\UpdatePerson as ApiUpdatePerson;
use Application\Actions\Admin\Api\Supplies\ListSupplies as ApiListSupplies;
use Application\Actions\Admin\Api\Supplies\CreateSupply as ApiCreateSupply;
use Application\Actions\Admin\Api\Supplies\UpdateSupply as ApiUpdateSupply;
use Application\Actions\Admin\Api\Supplies\DeleteSupply as ApiDeleteSupply;
use Application\Actions\Admin\Api\Supplies\CreateGroup as ApiCreateSupplyGroup;
use Application\Actions\Admin\Api\Supplies\UpdateGroup as ApiUpdateSupplyGroup;
use Application\Actions\Admin\Api\Supplies\DeleteGroup as ApiDeleteSupplyGroup;
use Application\Actions\Admin\Api\Supplies\SortGroups as ApiSortSupplyGroups;
use Application\Actions\Admin\Api\Supplies\CreateSupplier as ApiCreateSupplier;
use Application\Actions\Admin\Api\Supplies\UpdateSupplier as ApiUpdateSupplier;
use Application\Actions\Admin\Api\Supplies\DeleteSupplier as ApiDeleteSupplier;
use Application\Actions\Admin\Api\Recipes\ListRecipes as ApiListRecipes;
use Application\Actions\Admin\Api\Recipes\GetRecipe as ApiGetRecipe;
use Application\Actions\Admin\Api\Recipes\CreateRecipe as ApiCreateRecipe;
use Application\Actions\Admin\Api\Recipes\UpdateRecipe as ApiUpdateRecipe;
use Application\Actions\Admin\Api\Recipes\DeleteRecipe as ApiDeleteRecipe;
use Application\Actions\Admin\Api\Recipes\DuplicateRecipe as ApiDuplicateRecipe;
use Application\Actions\Admin\Api\Recipes\AddIngredient as ApiAddIngredient;
use Application\Actions\Admin\Api\Recipes\UpdateIngredient as ApiUpdateIngredient;
use Application\Actions\Admin\Api\Recipes\DeleteIngredient as ApiDeleteIngredient;
use Application\Actions\Admin\Api\Recipes\SetMenuItemRecipe as ApiSetMenuItemRecipe;
use Application\Actions\Admin\Api\Menus\CreateMenu as ApiCreateMenu;
use Application\Actions\Admin\Api\Menus\GetMenu as ApiGetMenu;
use Application\Actions\Admin\Api\Menus\UpdateMenu as ApiUpdateMenu;
use Application\Actions\Admin\Api\Menus\SortSections as ApiSortSections;
use Application\Actions\Admin\Api\Sections\CreateSection as ApiCreateSection;
use Application\Actions\Admin\Api\Sections\UpdateSection as ApiUpdateSection;
use Application\Actions\Admin\Api\Sections\DeleteSection as ApiDeleteSection;
use Application\Actions\Admin\Api\Sections\CopySection as ApiCopySection;
use Application\Actions\Admin\Api\Sections\ApplyDefaultGroups as ApiApplyDefaultGroups;
use Application\Actions\Admin\Api\Sections\SortItems as ApiSortItems;
use Application\Actions\Admin\Api\Items\CreateItem as ApiCreateItem;
use Application\Actions\Admin\Api\Items\UpdateItem as ApiUpdateItem;
use Application\Actions\Admin\Api\Items\DeleteItem as ApiDeleteItem;
use Application\Actions\Admin\Api\Items\CopyItems as ApiCopyItems;
use Application\Actions\Admin\Api\Items\BulkStock as ApiBulkStock;
use Application\Actions\Login;
use Application\Actions\Logout;
use Application\Actions\Sdp;
use Application\Actions\PrinterStatus;
use Application\Actions\Admin\Permissions;
use Application\Actions\Admin\Roles;
use Application\Actions\Admin\CreatePrintJob;
use Application\Actions\Admin\GraphQl;
use Application\Actions\Admin\Homepage as AdminHomepage;
use Application\Actions\Admin\Api\Dashboard\ListData as ApiDashboardListData;
use Application\Actions\Admin\Orders as AdminOrders;
use Application\Actions\Admin\ShoppingLists as AdminShoppingLists;
use Application\Actions\Admin\Settings as AdminSettings;
use Application\Actions\Admin\Api\Settings\ListSettings as ApiListSettings;
use Application\Actions\Admin\Api\Settings\SaveSection as ApiSaveSettingsSection;
use Application\Actions\Admin\Api\Reservations\DeleteReservation as ApiDeleteReservation;
use Application\Actions\Admin\Api\Reservations\EditReservation as ApiEditReservation;
use Application\Actions\Admin\Api\Reservations\ListData as ApiListReservations;
use Application\Actions\Admin\Api\Reservations\SearchReservations as ApiSearchReservations;
use Application\Actions\Admin\Reservations as AdminReservations;
use Application\Actions\Admin\Languages;
use Application\Actions\Admin\Menus as AdminMenus;
use Application\Actions\Admin\MenuItemStatistics;
use Application\Actions\Admin\MenuSectionStatistics;
use Application\Actions\Admin\Predict;
use Application\Actions\Admin\Printers;
use Application\Actions\Admin\PrinterRequests;
use Application\Actions\Admin\PrinterRequestsData;
use Application\Actions\Admin\PrintQueue;
use Application\Actions\Admin\Attendance;
use Application\Actions\Admin\Rota;
use Application\Actions\Admin\Reports;
use Application\Actions\Admin\PrintRecipe;
use Application\Actions\Admin\Recipes;
use Application\Actions\Admin\Staff;
use Application\Actions\Admin\Timesheets;
use Application\Actions\Admin\TimesheetsRedirect;
use Application\Actions\ShoppingListsApp\Api\ListData as ShoppingListsApiListData;
use Application\Actions\ShoppingListsApp\Api\SaveList as ShoppingListsApiSaveList;
use Application\Actions\ShoppingListsApp\ShoppingApp as ShoppingListsAppShoppingApp;
use Application\Actions\Admin\Suppliers;
use Application\Actions\Admin\Supplies;
use Application\Actions\Admin\Tables;
use Application\Actions\Admin\UpdateUser;
use Application\Actions\Admin\Users;
use Application\Actions\Admin\UserOrders;
use Application\Actions\Admin\ViewOrder;
use Application\Actions\Admin\ScanInvoice;
use Application\Actions\Admin\ScanInvoiceQr;
use Application\Actions\Admin\ReviewInvoice;
use Application\Actions\Admin\ConfirmInvoice;
use Application\Actions\Admin\Invoices;
use Application\Actions\Admin\ViewInvoice;
use Application\Actions\Admin\LinkInvoiceEntry;
use Application\Actions\Admin\SupplyAliases;
use Application\Actions\Admin\DeleteSupplyAlias;
use Application\Actions\OrdersApp\Homepage as OrdersAppHomepage;
use Application\Actions\OrdersApp\Api\BoardData as OrdersApiBoardData;
use Application\Actions\OrdersApp\Api\ShowOrder as OrdersApiShowOrder;
use Application\Actions\OrdersApp\Api\ShowMenu as OrdersApiShowMenu;
use Application\Actions\OrdersApp\Api\OpenTable as OrdersApiOpenTable;
use Application\Actions\OrdersApp\Api\SetGuests as OrdersApiSetGuests;
use Application\Actions\OrdersApp\Api\SendRound as OrdersApiSendRound;
use Application\Actions\OrdersApp\Api\FireLines as OrdersApiFireLines;
use Application\Actions\OrdersApp\Api\ChangeQuantity as OrdersApiChangeQuantity;
use Application\Actions\OrdersApp\Api\SetDiscount as OrdersApiSetDiscount;
use Application\Actions\OrdersApp\Api\SetFamily as OrdersApiSetFamily;
use Application\Actions\OrdersApp\Api\MoveLine as OrdersApiMoveLine;
use Application\Actions\OrdersApp\Api\MoveTable as OrdersApiMoveTable;
use Application\Actions\OrdersApp\Api\TakePayment as OrdersApiTakePayment;
use Application\Actions\OrdersApp\Api\VoidPayment as OrdersApiVoidPayment;
use Application\Actions\OrdersApp\Api\CloseOrder as OrdersApiCloseOrder;
use Application\Actions\OrdersApp\Api\BillPrinted as OrdersApiBillPrinted;
use Application\Actions\TakeOutApp\Homepage as TakeOutAppHomepage;
use Application\Actions\TakeOutApp\Api\ListData as TakeOutAppListData;
use Application\Actions\TakeOutApp\CreateOrder as TakeOutAppCreateOrder;
use Application\Actions\TakeOutApp\UpdateOrder as TakeOutAppUpdateOrder;
use Application\Actions\TakeOutApp\Payment as TakeOutAppPayment;
use Application\Actions\TakeOutApp\CancelOrder as TakeOutAppCancelOrder;
use Application\Actions\TakeOutApp\PendingRequests as TakeOutAppPendingRequests;
use Application\Actions\TakeOutApp\AcceptRequest as TakeOutAppAcceptRequest;
use Application\Actions\TakeOutApp\RejectRequest as TakeOutAppRejectRequest;
use Application\Actions\CustomerSite\Welcome as CustomerSiteWelcome;
use Application\Actions\CustomerSite\Menu as CustomerSiteMenu;
use Application\Actions\CustomerSite\SubmitRequest as CustomerSiteSubmitRequest;
use Application\Actions\CustomerSite\Status as CustomerSiteStatus;
use Application\Actions\CustomerSite\StatusPoll as CustomerSiteStatusPoll;
use Application\Actions\ReservationsApp\ReservationsApp;
use Application\Actions\ReservationsApp\Api\ListData as ReservationsApiListData;
use Application\Actions\ReservationsApp\Api\CreateReservation as ReservationsApiCreate;
use Application\Actions\ReservationsApp\Api\UpdateReservation as ReservationsApiUpdate;
use Application\Actions\ReservationsApp\Api\SetStatus as ReservationsApiSetStatus;
use Application\Actions\ReservationsApp\Api\AssignTables as ReservationsApiAssignTables;
use Application\Actions\ReservationsApp\Api\SetDuration as ReservationsApiSetDuration;
use Application\Actions\UsersApp\Home as UsersAppHome;
use Application\Actions\UsersApp\Hours as UsersAppHours;
use Application\Actions\UsersApp\ScansRedirect as UsersAppScansRedirect;
use Application\Actions\UsersApp\Orders as UsersAppOrders;
use Application\Actions\UsersApp\CreateOrderRedirect as UsersAppCreateOrderRedirect;
use Application\Actions\UsersApp\Api\ListStaffOrders as ApiListStaffOrders;
use Application\Actions\UsersApp\Api\CreateStaffOrder as ApiCreateStaffOrder;
use Application\Actions\UsersApp\UpdatePin as UsersAppUpdatePin;
use Application\Actions\UsersApp\Api\HomeData as ApiHomeData;
use Application\Actions\UsersApp\Api\ListHours as ApiListHours;
use Application\Actions\UsersApp\Api\ToggleShift as ApiToggleShift;
use Application\Actions\Api\ApiGraphQl;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authentication;
use Middleware\Authorization;
use Middleware\Globals;
use Middleware\Menus;
use Middleware\TokenAuthentication;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app, $container) {
    $app->get('/[{language:[a-z]{2}}]', Homepage::class);

    $app->map(['GET', 'POST'], '/login', Login::class);
    $app->get('/logout', Logout::class);

    $app->map(['GET', 'POST'], '/printers/sdp', Sdp::class)
        ->add(\Middleware\PrinterRequestLogger::class);
    $app->map(['GET', 'POST'], '/printers/status', PrinterStatus::class)
        ->add(\Middleware\PrinterRequestLogger::class);

    $app->group('/admin', function (RouteCollectorProxy $group) {
        $group->get('/', AdminHomepage::class);

        $group->get('/orders', AdminOrders::class);
        $group->get('/orders/view', ViewOrder::class);

        // Shopping Lists (read only; the office's historical view over the buying app's lists).
        $group->get('/shopping-lists', AdminShoppingLists::class);
        // Reservations (back office): today's bookings as a list; the only write is a hard delete.
        $group->get('/reservations', AdminReservations::class);
        $group->get('/api/reservations', ApiListReservations::class);
        $group->get('/api/reservations/search', ApiSearchReservations::class);
        $group->put('/api/reservations/{id:[0-9]+}', ApiEditReservation::class);
        $group->delete('/api/reservations/{id:[0-9]+}', ApiDeleteReservation::class);

        // Settings (B14). Only the sections in SettingsSchema are stored; the rest of the page is still layout only.
        $group->get('/settings', AdminSettings::class);
        $group->get('/api/settings', ApiListSettings::class);
        $group->put('/api/settings/{section:[a-z_]+}', ApiSaveSettingsSection::class);

        $group->get('/tables', Tables::class);
        // JSON API — Tables (fixed sub-paths before {id} patterns)
        $group->get('/api/tables', ApiListTables::class);
        $group->post('/api/tables', ApiCreateTable::class);
        $group->put('/api/tables/order', ApiSortTables::class);
        $group->put('/api/tables/{id:[0-9]+}', ApiUpdateTable::class);
        $group->delete('/api/tables/{id:[0-9]+}', ApiDeleteTable::class);

        // JSON API — Menus
        $group->get('/api/menus', ApiListMenus::class);
        $group->post('/api/menus', ApiCreateMenu::class);
        $group->get('/api/menus/{id:[0-9]+}', ApiGetMenu::class);
        $group->put('/api/menus/{id:[0-9]+}', ApiUpdateMenu::class);
        $group->put('/api/menus/{id:[0-9]+}/sections/order', ApiSortSections::class);

        // JSON API — Sections
        $group->post('/api/menus/{id:[0-9]+}/sections', ApiCreateSection::class);
        $group->put('/api/sections/{id:[0-9]+}', ApiUpdateSection::class);
        $group->delete('/api/sections/{id:[0-9]+}', ApiDeleteSection::class);
        $group->post('/api/sections/{id:[0-9]+}/copy', ApiCopySection::class);
        $group->post('/api/sections/{id:[0-9]+}/apply-default-groups', ApiApplyDefaultGroups::class);
        $group->put('/api/sections/{id:[0-9]+}/items/order', ApiSortItems::class);

        // JSON API — Items (fixed sub-paths before {id})
        $group->post('/api/sections/{id:[0-9]+}/items', ApiCreateItem::class);
        $group->post('/api/items/copy', ApiCopyItems::class);
        $group->put('/api/items/stock', ApiBulkStock::class);
        $group->put('/api/items/{id:[0-9]+}', ApiUpdateItem::class);
        $group->delete('/api/items/{id:[0-9]+}', ApiDeleteItem::class);

        // JSON API — Languages (fixed sub-paths before {id} patterns)
        $group->get('/api/languages', ApiListLanguages::class);
        $group->post('/api/languages', ApiCreateLanguage::class);
        $group->put('/api/languages/{id:[0-9]+}/default', ApiSetDefaultLanguage::class);
        $group->put('/api/languages/{id:[0-9]+}', ApiUpdateLanguage::class);
        $group->delete('/api/languages/{id:[0-9]+}', ApiDeleteLanguage::class);

        // JSON API — Strings (the Κείμενα tab of the languages page)
        $group->get('/api/strings', ApiListStrings::class);
        $group->put('/api/strings/{id:[0-9]+}', ApiSetTranslation::class);

        // JSON API — Dashboard (read only): the front door's payload, polled by the page.
        $group->get('/api/dashboard', ApiDashboardListData::class);

        // JSON API — Reports (read only).
        $group->get('/api/reports', ApiListReport::class);

        // JSON API — Timesheets (the page at /admin/timesheets). Matched by the stored path `admin/api/timesheets`
        // (an unanchored regex), so the write routes that join this block need no permission row of their own.
        $group->get('/api/timesheets', ApiListTimesheet::class);
        // The writes of a person's recorded shifts. All three take the person's advisory lock (HoursSupport::write),
        // the one the employee's clock toggle takes, so a manager's save and a tap serialise.
        $group->post('/api/timesheets/{personId:[0-9]+}/entries', ApiAddTimesheetEntry::class);
        $group->put('/api/timesheets/entries/{scanId:[0-9]+}', ApiEditTimesheetEntry::class);
        $group->delete('/api/timesheets/entries/{scanId:[0-9]+}', ApiDeleteTimesheetEntry::class);

        // JSON API — Attendance (the page at /admin/attendance). Matched by the stored path `admin/api/attendance`
        // (an unanchored regex), so the write routes that join this block need no permission row of their own.
        $group->get('/api/attendance', ApiListAttendance::class);
        // Inline edit/delete of one recorded shift, answering the attendance DAY. Both take the shift's person's
        // advisory lock (HoursSupport::write, via the Timesheets write core), the one the employee's clock toggle takes.
        $group->put('/api/attendance/entries/{scanId:[0-9]+}', ApiEditAttendanceEntry::class);
        $group->delete('/api/attendance/entries/{scanId:[0-9]+}', ApiDeleteAttendanceEntry::class);
        // JSON API — Orders (the page at /admin/orders): read, plus a hard delete. The stored path `admin/api/orders`
        // (an unanchored regex) covers the delete, so it needs no permission row of its own.
        $group->get('/api/orders', ApiListOrders::class);
        $group->get('/api/orders/{id:[0-9]+}', ApiShowOrder::class);
        $group->delete('/api/orders/{id:[0-9]+}', ApiDeleteOrder::class);

        // JSON API — Shopping Lists (read only; the page at /admin/shopping-lists).
        $group->get('/api/shopping-lists', ApiListShoppingLists::class);
        $group->get('/api/shopping-lists/{id:[0-9]+}', ApiShowShoppingList::class);

        // JSON API — Rota (the page at /admin/rota). Matched by the stored path `admin/api/rota` (an unanchored
        // regex), so the write routes that join this block need no permission row of their own.
        $group->get('/api/rota', ApiListRota::class);
        $group->post('/api/rota/shifts', ApiCreateRotaShift::class);
        $group->put('/api/rota/shifts/{id:[0-9]+}', ApiUpdateRotaShift::class);
        $group->delete('/api/rota/shifts/{id:[0-9]+}', ApiDeleteRotaShift::class);
        $group->post('/api/rota/copy-week', ApiCopyRotaWeek::class);

        // JSON API — Forecast (the page at /admin/predict). Matched by the stored path `admin/api/predict` (an
        // unanchored regex), so the exclusion writes need no permission row of their own.
        $group->get('/api/predict', ApiListPredict::class);
        $group->put('/api/predict/excluded/{day:\d{4}-\d{2}-\d{2}}', ApiExcludePredictDay::class);
        $group->delete('/api/predict/excluded/{day:\d{4}-\d{2}-\d{2}}', ApiIncludePredictDay::class);

        // JSON API — Printers. The write paths are matched by the same stored permission path as the read one
        // (`admin/api/printers` is an unanchored regex), so they need no permission row of their own.
        $group->get('/api/printers', ApiListPrinters::class);
        $group->post('/api/printers', ApiCreatePrinter::class);
        $group->put('/api/printers/{id:[0-9]+}', ApiUpdatePrinter::class);
        $group->delete('/api/printers/{id:[0-9]+}', ApiDeletePrinter::class);
        $group->post('/api/printers/{id:[0-9]+}/test', ApiTestPrinter::class);
        $group->post('/api/printers/{id:[0-9]+}/retry', ApiRetryPrinterJobs::class);
        $group->post('/api/printers/{id:[0-9]+}/discard', ApiDiscardPrinterJobs::class);

        // JSON API — Print queue. Every print-queue route is matched by the one stored permission path
        // `admin/api/print-jobs` (an unanchored regex), so none needs a row of its own. The write routes
        // (retry, cancel, move, ...) join this block as `/api/print-jobs/{id:[0-9]+}/<verb>` and fixed sub-paths
        // (`retry-all`, `clear-printed`) before any `{id}` route a parameter could swallow.
        $group->get('/api/print-jobs', ApiListPrintJobs::class);
        $group->get('/api/print-jobs/{id:[0-9]+}', ApiGetPrintJob::class);
        $group->post('/api/print-jobs/retry-all', ApiRetryAllFailedPrintJobs::class);
        $group->post('/api/print-jobs/clear-printed', ApiClearPrintedJobs::class);
        $group->post('/api/print-jobs/{id:[0-9]+}/retry', ApiRetryPrintJob::class);
        $group->post('/api/print-jobs/{id:[0-9]+}/cancel', ApiCancelPrintJob::class);
        $group->post('/api/print-jobs/{id:[0-9]+}/move', ApiMovePrintJob::class);
        $group->post('/api/print-jobs/{id:[0-9]+}/print-again', ApiPrintJobAgain::class);

        // JSON API — Staff
        $group->get('/api/staff', ApiListStaff::class);
        $group->post('/api/staff', ApiCreatePerson::class);
        $group->put('/api/staff/{id:[0-9]+}', ApiUpdatePerson::class);
        $group->delete('/api/staff/{id:[0-9]+}', ApiDeletePerson::class);
        $group->post('/api/roles', ApiCreateRole::class);
        $group->put('/api/roles/{id:[0-9]+}', ApiUpdateRole::class);
        $group->delete('/api/roles/{id:[0-9]+}', ApiDeleteRole::class);
        $group->put('/api/permissions/{id:[0-9]+}', ApiSetPermissionRoles::class);

        // JSON API — Supplies
        $group->get('/api/supplies', ApiListSupplies::class);
        $group->post('/api/supplies', ApiCreateSupply::class);
        $group->put('/api/supplies/{id:[0-9]+}', ApiUpdateSupply::class);
        $group->delete('/api/supplies/{id:[0-9]+}', ApiDeleteSupply::class);
        $group->post('/api/supply-groups', ApiCreateSupplyGroup::class);
        $group->put('/api/supply-groups/order', ApiSortSupplyGroups::class);
        $group->put('/api/supply-groups/{id:[0-9]+}', ApiUpdateSupplyGroup::class);
        $group->delete('/api/supply-groups/{id:[0-9]+}', ApiDeleteSupplyGroup::class);
        $group->post('/api/suppliers', ApiCreateSupplier::class);
        $group->put('/api/suppliers/{id:[0-9]+}', ApiUpdateSupplier::class);
        $group->delete('/api/suppliers/{id:[0-9]+}', ApiDeleteSupplier::class);

        // JSON API — Recipes
        $group->get('/api/recipes', ApiListRecipes::class);
        $group->post('/api/recipes', ApiCreateRecipe::class);
        $group->post('/api/recipes/{id:[0-9]+}/duplicate', ApiDuplicateRecipe::class);
        $group->get('/api/recipes/{id:[0-9]+}', ApiGetRecipe::class);
        $group->put('/api/recipes/{id:[0-9]+}', ApiUpdateRecipe::class);
        $group->delete('/api/recipes/{id:[0-9]+}', ApiDeleteRecipe::class);
        $group->post('/api/recipes/{id:[0-9]+}/ingredients', ApiAddIngredient::class);
        $group->put('/api/ingredients/{id:[0-9]+}', ApiUpdateIngredient::class);
        $group->delete('/api/ingredients/{id:[0-9]+}', ApiDeleteIngredient::class);
        $group->put('/api/menu-items/{id:[0-9]+}/recipe', ApiSetMenuItemRecipe::class);

        $group->get('/menus', AdminMenus::class);        
        $group->get('/menu-sections/statistics', MenuSectionStatistics::class);
        
        $group->get('/recipes', Recipes::class);
        $group->get('/staff', Staff::class);
        $group->get('/recipes/print', PrintRecipe::class);
        $group->get('/menu-items/statistics', MenuItemStatistics::class);
        

        $group->get('/roles', Roles::class);
        $group->get('/permissions', Permissions::class);
        $group->get('/users', Users::class);
        $group->get('/users/update', UpdateUser::class);
        $group->get('/users/orders', UserOrders::class);

        // The per-employee month table moved to the Timesheets page; the old address redirects there.
        // The raw scans list and its create/update/delete were dropped 2026-11-04 — editing is on Timesheets now.
        $group->get('/scans/user', TimesheetsRedirect::class);
        $group->get('/timesheets', Timesheets::class);
        // The Who's working screen (read-only, brand new: no legacy page behind it, so nothing redirects here).
        $group->get('/attendance', Attendance::class);
        // The planned-shift rota (back-office, brand new).
        $group->get('/rota', Rota::class);

        $group->get('/supplies', Supplies::class);

        $group->get('/suppliers', Suppliers::class);

        $group->get('/invoices', Invoices::class);
        $group->map(['GET', 'POST'], '/invoices/scan', ScanInvoice::class);
        $group->map(['GET', 'POST'], '/invoices/scan-qr', ScanInvoiceQr::class);
        $group->get('/invoices/review', ReviewInvoice::class);
        $group->post('/invoices/confirm', ConfirmInvoice::class);
        $group->get('/invoices/view', ViewInvoice::class);
        $group->post('/invoices/link-entry', LinkInvoiceEntry::class);

        $group->get('/supply-aliases', SupplyAliases::class);
        $group->get('/supply-aliases/delete', DeleteSupplyAlias::class);

        $group->get('/languages', Languages::class);

        $group->get('/printers', Printers::class);
        $group->get('/printers/requests', PrinterRequests::class);
        $group->get('/printers/requests/data', PrinterRequestsData::class);
        $group->get('/print-jobs', PrintQueue::class);
        $group->post('/print-jobs/create', CreatePrintJob::class);
        $group->get('/reports', Reports::class);
        $group->get('/predict', Predict::class);

        $group->post('/graph-ql', GraphQl::class);
    })
    ->add(\Middleware\Authentication::class)
    ->add(\Middleware\Authorization::class)
    ->add(\Middleware\Menus::class);

    $app->group('/orders-app', function (RouteCollectorProxy $group) {
        $group->get('/', OrdersAppHomepage::class);
        $group->get('/api/data', OrdersApiBoardData::class);
        $group->get('/api/orders/{id:[0-9]+}', OrdersApiShowOrder::class);
        $group->get('/api/menu', OrdersApiShowMenu::class);
        $group->post('/api/orders', OrdersApiOpenTable::class);
        $group->put('/api/orders/{id:[0-9]+}/guests', OrdersApiSetGuests::class);
        $group->post('/api/orders/{id:[0-9]+}/rounds', OrdersApiSendRound::class);
        $group->post('/api/orders/{id:[0-9]+}/fire', OrdersApiFireLines::class);
        $group->put('/api/lines/{id:[0-9]+}/quantity', OrdersApiChangeQuantity::class);
        $group->put('/api/lines/{id:[0-9]+}/discount', OrdersApiSetDiscount::class);
        $group->put('/api/lines/{id:[0-9]+}/family', OrdersApiSetFamily::class);
        $group->post('/api/lines/{id:[0-9]+}/move', OrdersApiMoveLine::class);
        $group->post('/api/orders/{id:[0-9]+}/move', OrdersApiMoveTable::class);
        $group->post('/api/orders/{id:[0-9]+}/payments', OrdersApiTakePayment::class);
        $group->delete('/api/payments/{id:[0-9]+}', OrdersApiVoidPayment::class);
        $group->post('/api/orders/{id:[0-9]+}/close', OrdersApiCloseOrder::class);
        $group->post('/api/orders/{id:[0-9]+}/bill-printed', OrdersApiBillPrinted::class);
    })
    ->add(new Authorization($container->get(UserPermissionsRepository::class)))
    ->add(new Authentication());

    $app->group('/take-out', function (RouteCollectorProxy $group) {
        $group->get('/', TakeOutAppHomepage::class);
        $group->get('/api/data', TakeOutAppListData::class);
        $group->post('/api/orders/{id:[0-9]+}/cancel', TakeOutAppCancelOrder::class);
        $group->post('/create', TakeOutAppCreateOrder::class);
        $group->post('/update', TakeOutAppUpdateOrder::class);
        $group->post('/payment', TakeOutAppPayment::class);
        $group->get('/requests/pending', TakeOutAppPendingRequests::class);
        $group->post('/requests/{id}/accept', TakeOutAppAcceptRequest::class);
        $group->post('/requests/{id}/reject', TakeOutAppRejectRequest::class);
    })
    ->add(new Authorization($container->get(UserPermissionsRepository::class)))
    ->add(new Authentication());

    $app->group('/reservations-app', function (RouteCollectorProxy $group) {
        $group->get('/', ReservationsApp::class);
        $group->get('/api/data', ReservationsApiListData::class);
        $group->post('/api/reservations', ReservationsApiCreate::class);
        $group->put('/api/reservations/{id:[0-9]+}', ReservationsApiUpdate::class);
        $group->put('/api/reservations/{id:[0-9]+}/status', ReservationsApiSetStatus::class);
        $group->put('/api/reservations/{id:[0-9]+}/tables', ReservationsApiAssignTables::class);
        $group->put('/api/reservations/{id:[0-9]+}/duration', ReservationsApiSetDuration::class);
    })
    ->add(new Authorization($container->get(UserPermissionsRepository::class)))
    ->add(new Authentication());

    $app->group('/shopping-lists-app', function (RouteCollectorProxy $group) {
        $group->get('', ShoppingListsAppShoppingApp::class);
        // The legacy page's address lives on in bookmarks, PWA shortcuts and the homepage/orders links.
        $group->get('/update', fn($request, $response) => $response->withHeader('Location', '/shopping-lists-app')->withStatus(302));
        $group->get('/api/data', ShoppingListsApiListData::class);
        $group->post('/api/list', ShoppingListsApiSaveList::class);
    })
    ->add(new Authorization($container->get(UserPermissionsRepository::class)))
    ->add(new Authentication());

    $app->group('/users-app', function (RouteCollectorProxy $group) {
        $group->get('/', UsersAppHome::class);
        $group->get('/hours', UsersAppHours::class);
        $group->get('/scans', UsersAppScansRedirect::class);
        $group->get('/orders', UsersAppOrders::class);
        $group->get('/create-order', UsersAppCreateOrderRedirect::class);
        $group->map(['GET', 'POST'], '/update-pin', UsersAppUpdatePin::class);
        $group->get('/api/home', ApiHomeData::class);
        $group->get('/api/hours', ApiListHours::class);
        $group->post('/api/hours/toggle', ApiToggleShift::class);
        $group->get('/api/orders', ApiListStaffOrders::class);
        $group->post('/api/orders', ApiCreateStaffOrder::class);
    })
    ->add(new Authorization($container->get(UserPermissionsRepository::class)))
    ->add(new Authentication());

    $app->group('/order', function (RouteCollectorProxy $group) {
        $group->get('/', CustomerSiteWelcome::class);
        $group->get('/menu', CustomerSiteMenu::class);
        $group->post('/submit', CustomerSiteSubmitRequest::class);
        $group->get('/status/{token}', CustomerSiteStatus::class);
        $group->get('/status/{token}/poll', CustomerSiteStatusPoll::class);
    });

    // Unauthenticated: login only. The schema is shared; other operations
    // fail without a session user / role, so this is safe.
    $app->post('/api/login', ApiGraphQl::class);

    $app->group('/api', function (RouteCollectorProxy $group) {
        $group->post('/graph-ql', ApiGraphQl::class);
    })
    ->add(new TokenAuthentication($container->get(Application\Services\ApiTokenService::class)));

    $app->add(\Middleware\Globals::class);
};
