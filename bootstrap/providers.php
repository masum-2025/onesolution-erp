<?php

use App\Platform\Access\AccessServiceProvider;
use App\Platform\Addons\AddonsServiceProvider;
use App\Platform\Ai\AiServiceProvider;
use App\Platform\Analytics\AnalyticsServiceProvider;
use App\Platform\Audit\AuditServiceProvider;
use App\Platform\Billing\BillingServiceProvider;
use App\Platform\Connections\ConnectionsServiceProvider;
use App\Platform\Countries\CountriesServiceProvider;
use App\Platform\DataExport\DataExportServiceProvider;
use App\Platform\Demo\DemoServiceProvider;
use App\Platform\Identity\IdentityServiceProvider;
use App\Platform\Install\InstallServiceProvider;
use App\Platform\Localization\LocalizationServiceProvider;
use App\Platform\Marketing\MarketingServiceProvider;
use App\Platform\Meta\MetaServiceProvider;
use App\Platform\Modules\ModulesServiceProvider;
use App\Platform\Monitoring\MonitoringServiceProvider;
use App\Platform\Notifications\NotificationsServiceProvider;
use App\Platform\Offline\OfflineServiceProvider;
use App\Platform\Packaging\PackagingServiceProvider;
use App\Platform\PageExports\PageExportsServiceProvider;
use App\Platform\PartnerApi\PartnerApiServiceProvider;
use App\Platform\Partners\PartnersServiceProvider;
use App\Platform\Payments\PaymentsServiceProvider;
use App\Platform\Portal\PortalServiceProvider;
use App\Platform\Rules\RulesServiceProvider;
use App\Platform\Security\SecurityServiceProvider;
use App\Platform\SupportAccess\SupportAccessServiceProvider;
use App\Platform\Tenancy\TenancyServiceProvider;
use App\Platform\Transfers\TransfersServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    InstallServiceProvider::class,
    TenancyServiceProvider::class,
    LocalizationServiceProvider::class,
    PartnersServiceProvider::class,
    PackagingServiceProvider::class,
    ModulesServiceProvider::class,
    RulesServiceProvider::class,
    AccessServiceProvider::class,
    SupportAccessServiceProvider::class,
    DataExportServiceProvider::class,
    PageExportsServiceProvider::class,
    BillingServiceProvider::class,
    AddonsServiceProvider::class,
    PaymentsServiceProvider::class,
    MetaServiceProvider::class,
    AiServiceProvider::class,
    NotificationsServiceProvider::class,
    MarketingServiceProvider::class,
    TransfersServiceProvider::class,
    PartnerApiServiceProvider::class,
    IdentityServiceProvider::class,
    PortalServiceProvider::class,
    ConnectionsServiceProvider::class,
    CountriesServiceProvider::class,
    OfflineServiceProvider::class,
    SecurityServiceProvider::class,
    AuditServiceProvider::class,
    MonitoringServiceProvider::class,
    DemoServiceProvider::class,
    AnalyticsServiceProvider::class,
];
