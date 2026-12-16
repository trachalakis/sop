<?php

declare(strict_types=1);

use Domain\Entities\Language;
use Domain\Entities\PoString;
use Domain\Entities\Menu;
use Domain\Entities\Role;
use Domain\Entities\MenuSection;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryCancellation;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\Reservation;
use Application\Services\LogThrottle;
use Domain\Entities\Printer;
use Domain\Entities\PrintJob;
use Domain\Entities\OrderPayment;
use Domain\Entities\RotaShift;
use Domain\Entities\ForecastExcludedDay;
use Domain\Entities\Setting;
use Domain\Entities\VatRate;
use Domain\Entities\Scan;
use Domain\Entities\Recipe;
use Domain\Entities\ShoppingList;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Entities\Supplier;
use Domain\Entities\SupplyPriceHistory;
use Domain\Entities\Table;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Entities\Invoice;
use Domain\Entities\InvoiceEntry;
use Domain\Entities\SupplyAlias;
use Domain\Entities\TakeOutRequest;
use Domain\Repositories\TakeOutRequestsRepository;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PoStringsRepository;
use Domain\Repositories\RolesRepository;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\OrderEntriesRepository;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\UserPermissionsRepository;
use Domain\Repositories\RecipesRepository;
use Domain\Repositories\ShoppingListsRepository;
use Domain\Repositories\SuppliesRepository;
use Domain\Repositories\SupplyPriceHistoryRepository;
use Domain\Repositories\OrderPaymentsRepository;
use Domain\Repositories\RotaShiftsRepository;
use Domain\Repositories\ForecastExcludedDaysRepository;
use Domain\Repositories\SettingsRepository;
use Domain\Repositories\VatRatesRepository;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\UsersRepository;
use Domain\Repositories\OrderEntryCancellationsRepository;
use Domain\Repositories\ReservationsRepository;
use Domain\Repositories\TablesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\OrderEntryGroupsRepository;
use Domain\Repositories\SuppliersRepository;
use Domain\Repositories\SupplyGroupsRepository;
use Domain\Repositories\InvoicesRepository;
use Domain\Repositories\InvoiceEntriesRepository;
use Domain\Repositories\SupplyAliasesRepository;
use Domain\Repositories\ApiTokensRepository;
use Domain\Entities\ApiToken;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Slim\Views\Twig;
use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Settings\Settings;
use Application\Assets\PublicAsset;
use Application\Assets\ViteManifest;
use Application\Services\OrdersReportService;
use Application\Services\ReportService;
use Application\Services\ScansReportService;
use Application\Services\InvoiceParserService;
use Application\Services\ApiTokenService;
use Application\Services\TakeOutOrderFactory;
use Application\Services\Translator;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Application\Actions\Admin\Api\PrintQueue\ListJobs;
use Application\Actions\Admin\Api\PrintQueue\QueueSupport;
use Domain\Services\PrintJobCreator;
use Domain\Services\PrintJobRetention;
use Doctrine\ORM\ORMSetup;
use Monolog\Logger;
use Monolog\Handler\RotatingFileHandler;


return function (ContainerBuilder $containerBuilder) {
    $containerBuilder->addDefinitions([
        /*Mailer::class => function (ContainerInterface $c) {
            $settings = $c->get('settings')['mailer'];

            $transport = Transport::fromDsn(sprintf('smtp://%s:%s@%s:%s',
            	$settings['username'],
            	$settings['password'],
            	$settings['host'],
            	$settings['port']
        	));

            return $mailer = new Mailer($transport);

        },*/
        Logger::class => function (ContainerInterface $c) {
            $loggerSettings = $c->get('settings')['logger'];

            $logger = new Logger($loggerSettings['name']);
            $logger->pushHandler(new RotatingFileHandler($loggerSettings['file']));

            return $logger;
        },
        Twig::class => function (ContainerInterface $c) {
            $settings = $c->get('settings')['twig'];

            $options = $settings['options'];
            $options['cache'] = $options['cacheEnabled'] ? $options['cachePath'] : false;

            $twig = Twig::create($settings['paths'], $options);

            // Resolved lazily, like vite_asset below: this factory runs for every Twig-rendering request, and only a
            // page that actually renders a |_ should pay for the string store.
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('_', function ($string) use ($c) {
                return $c->get(Translator::class)->translate((string) $string);
            }));

            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('vite_asset', function (string $entry) use ($c) {
                return $c->get(ViteManifest::class)->resolve($entry);
            }));

            // vite_asset's sibling, for the plain public/ files no build step hashes.
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('asset', function (string $path) use ($c) {
                return $c->get(PublicAsset::class)->url($path);
            }));

            return $twig;
        },
        ViteManifest::class => function () {
            return new ViteManifest(
                __DIR__ . '/../public/assets/admin/dist/.vite/manifest.json',
                '/assets/admin/dist/'
            );
        },
        PublicAsset::class => function () {
            return new PublicAsset(__DIR__ . '/../public');
        },
        Settings::class => function (ContainerInterface $c) {
            $settings = $c->get('settings');

            return new Settings($settings);
        },
        EntityManager::class => function (ContainerInterface $c) {
            $dbSettings = $c->get('settings')['db'];

            $config = ORMSetup::createAttributeMetadataConfig(
                paths: [__DIR__ . '/../src/Domain/Entities'],
                isDevMode: true,
            );
            $config->enableNativeLazyObjects(true);
            $config->addCustomDatetimeFunction('DATE', DoctrineExtensions\Query\Postgresql\Date::class);
            
            // `datetimetz` (the scans' timestamps) reads a fractional-second timestamptz instead of throwing on it.
            Doctrine\DBAL\Types\Type::overrideType('datetimetz', Application\Database\LenientDateTimeTzType::class);

            $eventManager = new Doctrine\Common\EventManager();
            $eventManager->addEventListener(
                [Doctrine\ORM\Events::onFlush], 
                new Application\EventListeners\OnFlushListener($c)
            );
            
            $connection = DriverManager::getConnection([
                'driver' => 'pdo_pgsql',
                'host' => $dbSettings['host'],
                'user' => $dbSettings['username'],
                'password' => $dbSettings['password'],
                'dbname' => $dbSettings['databaseName'],
            ], $config);


            return new EntityManager($connection, $config, $eventManager);
        },
        LanguagesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Language::class);
        },
        MenusRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Menu::class);
        },
        MenuSectionsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(MenuSection::class);
        },
        MenuItemsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(MenuItem::class);
        },
        OrdersRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Order::class);
        },
        ApiTokensRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(ApiToken::class);
        },
        OrderEntriesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(OrderEntry::class);
        },
        OrderEntryCancellationsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(OrderEntryCancellation::class);
        },
        OrderEntryGroupsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(OrderEntryGroup::class);
        },
        ReservationsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Reservation::class);
        },
        // Beside the log it guards, so the same process owns both: see LogThrottle.
        LogThrottle::class => function (ContainerInterface $c) {
            return new LogThrottle(dirname($c->get('settings')['logger']['file']));
        },
        PrintersRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Printer::class);
        },
        TablesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Table::class);
        },
        UsersRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(User::class);
        },
        RolesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Role::class);
        },
        OrderPaymentsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(OrderPayment::class);
        },
        RotaShiftsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(RotaShift::class);
        },
        ForecastExcludedDaysRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(ForecastExcludedDay::class);
        },
        VatRatesRepository::class => fn (ContainerInterface $c) => $c->get(EntityManager::class)->getRepository(VatRate::class),
        SettingsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Setting::class);
        },
        ScansRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Scan::class);
        },
        SuppliesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Supply::class);
        },
        SupplyGroupsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(SupplyGroup::class);
        },
        SuppliersRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);
            return $em->getRepository(Supplier::class);
        },
        SupplyPriceHistoryRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(SupplyPriceHistory::class);
        },
        RecipesRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(Recipe::class);
        },
        OrdersReportService::class => function (ContainerInterface $c) {
            return new OrdersReportService(
                $c->get(RecipesRepository::class)
            );
        },
        ScansReportService::class => function (ContainerInterface $c) {
            return new ScansReportService();
        },
        // The EntityManager's own connection, for the services and actions whose queries are SQL and not entities.
        Connection::class => fn($c) => $c->get(EntityManager::class)->getConnection(),
        ReportService::class => function (ContainerInterface $c) {
            // The Reports page's aggregates are SQL, so the service takes the connection rather than the
            // EntityManager: nothing it answers is a hydrated entity.
            return new ReportService($c->get(Connection::class));
        },
        TakeOutOrderFactory::class => function (ContainerInterface $c) {
            return new TakeOutOrderFactory(
                $c->get(MenuItemsRepository::class),
                $c->get(OrdersRepository::class)
            );
        },
        ShoppingListsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(ShoppingList::class);
        },
        PrintJobsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(PrintJob::class);
        },
        PrintJobCreator::class => function (ContainerInterface $c) {
            return new PrintJobCreator(
                $c->get(EntityManager::class),
                $c->get(PrintJobRetention::class),
                // Read from $_SESSION at call time, NOT through the 'SessionUser' entry: PHP-DI caches that once, and on
                // /api/graph-ql the first resolution happens while the routes are registered (ApiTokenService ->
                // EntityManager -> OnFlushListener), before TokenAuthentication has filled $_SESSION['user'], so the
                // cached value is NULL for the whole request and every iOS job got created_by NULL.
                fn() => $_SESSION['user'] ?? null
            );
        },
        QueueSupport::class => function (ContainerInterface $c) {
            return new QueueSupport(
                $c->get(PrintJobsRepository::class),
                $c->get(EntityManager::class),
                $c->get(PrintJobRetention::class),
                $c->get(ListJobs::class),
                // Read from $_SESSION at call time, NOT through the 'SessionUser' entry: PHP-DI caches that once, and on
                // /api/graph-ql the first resolution happens while the routes are registered (ApiTokenService ->
                // EntityManager -> OnFlushListener), before TokenAuthentication has filled $_SESSION['user'], so the
                // cached value is NULL for the whole request and every iOS job got created_by NULL.
                fn() => $_SESSION['user'] ?? null
            );
        },
        PoStringsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(PoString::class);
        },
        UserPermissionsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(UserPermission::class);
        },
        InvoicesRepository::class => function (ContainerInterface $c) {
            return $c->get(EntityManager::class)->getRepository(Invoice::class);
        },
        InvoiceEntriesRepository::class => function (ContainerInterface $c) {
            return $c->get(EntityManager::class)->getRepository(InvoiceEntry::class);
        },
        SupplyAliasesRepository::class => function (ContainerInterface $c) {
            return $c->get(EntityManager::class)->getRepository(SupplyAlias::class);
        },
        TakeOutRequestsRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(TakeOutRequest::class);
        },
        InvoiceParserService::class => function (ContainerInterface $c) {
            return new InvoiceParserService($_ENV['ANTHROPIC_API_KEY']);
        },
        ApiTokenService::class => function (ContainerInterface $c) {
            return new ApiTokenService(
                $c->get(ApiTokensRepository::class)
            );
        },
        StaffApiSupport::class => function (ContainerInterface $c) {
            return new StaffApiSupport(
                $c->get(UsersRepository::class),
                $c->get(RolesRepository::class),
                $c->get(UserPermissionsRepository::class),
                $c->get(ScansRepository::class),
                $c->get(EntityManager::class),
                // Read lazily: the session user is only known once the request is being handled.
                fn() => $c->get('SessionUser')?->getId()
            );
        },
        'SessionUser' => function (ContainerInterface $c) {
            return $_SESSION['user'] ?? null;
        },
    ]);
};