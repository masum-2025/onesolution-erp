<?php

use Illuminate\Support\Facades\Route;
use Modules\FactoryErp\Http\Controllers\BtbLcController;
use Modules\FactoryErp\Http\Controllers\CuttingRoomController;
use Modules\FactoryErp\Http\Controllers\FloorController;
use Modules\FactoryErp\Http\Controllers\CapaController;
use Modules\FactoryErp\Http\Controllers\IncomingQcController;
use Modules\FactoryErp\Http\Controllers\InlineQcController;
use Modules\FactoryErp\Http\Controllers\JobOrderController;
use Modules\FactoryErp\Http\Controllers\LcController;
use Modules\FactoryErp\Http\Controllers\OrderController;
use Modules\FactoryErp\Http\Controllers\PackingController;
use Modules\FactoryErp\Http\Controllers\PieceController;
use Modules\FactoryErp\Http\Controllers\QcReportController;
use Modules\FactoryErp\Http\Controllers\ProductSetupController;
use Modules\FactoryErp\Http\Controllers\QcController;
use Modules\FactoryErp\Http\Controllers\SetupController;
use Modules\FactoryErp\Http\Controllers\SewingController;
use Modules\FactoryErp\Http\Controllers\ShipmentController;
use Modules\FactoryErp\Http\Controllers\ShopFloorController;
use Modules\FactoryErp\Http\Controllers\StyleController;

/*
| Factory ERP API (loaded by FactoryErpServiceProvider under /api, group
| "api"): a signed-in organization context, Factory ERP on there (403
| otherwise; it needs Inventory, Accounting and CRM), and the permission
| checked in each controller at the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:factory_erp'])
    ->prefix('organizations/{organization}/factory')
    ->group(function () {
        Route::get('setup', [SetupController::class, 'setup']);
        Route::get('buyers', [SetupController::class, 'buyers']);
        Route::get('fields', [SetupController::class, 'fields']);
        Route::get('attribute-sets', [ProductSetupController::class, 'attributeSets']);
        Route::get('stage-templates', [ProductSetupController::class, 'stageTemplates']);
        Route::get('terms', [ProductSetupController::class, 'terms']);
        Route::get('presets', [ProductSetupController::class, 'presets']);
        Route::get('styles', [StyleController::class, 'index']);
        Route::get('styles/{style}', [StyleController::class, 'show']);
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show']);
        Route::get('orders/{order}/requirements', [OrderController::class, 'requirements']);
        Route::get('orders/{order}/issues', [FloorController::class, 'issues']);
        Route::get('orders/{order}/cuttings', [FloorController::class, 'cuttings']);
        Route::get('orders/{order}/markers', [CuttingRoomController::class, 'markers']);
        Route::get('orders/{order}/bundles', [CuttingRoomController::class, 'bundles']);
        Route::get('orders/{order}/recuts', [CuttingRoomController::class, 'recuts']);
        Route::get('orders/{order}/cutting-summary', [CuttingRoomController::class, 'summary']);
        // A scanned bundle code: a scanner may fire fast, so its own limit.
        Route::get('bundles/lookup', [CuttingRoomController::class, 'lookup'])->middleware('throttle:factory-scans');
        Route::get('orders/{order}/stages', [ShopFloorController::class, 'orderStages']);
        Route::get('wip', [ShopFloorController::class, 'board']);
        Route::get('bundles/position', [ShopFloorController::class, 'bundle'])->middleware('throttle:factory-scans');
        Route::get('downtimes', [ShopFloorController::class, 'downtimes']);
        Route::get('downtime-reasons', [ShopFloorController::class, 'reasons']);
        Route::get('job-orders', [JobOrderController::class, 'index']);
        Route::get('job-orders/{job}', [JobOrderController::class, 'show']);
        Route::get('job-vendors', [JobOrderController::class, 'vendors']);
        Route::get('orders/{order}/progress', [FloorController::class, 'progress']);
        Route::get('orders/{order}/receipts', [FloorController::class, 'receipts']);
        Route::get('lines', [SewingController::class, 'lines']);
        Route::get('outputs', [SewingController::class, 'outputs']);
        Route::get('defect-types', [QcController::class, 'defectTypes']);
        Route::get('piece-tickets', [PieceController::class, 'tickets']);
        Route::get('orders/{order}/shipments', [ShipmentController::class, 'index']);
        Route::get('shipments/{shipment}', [ShipmentController::class, 'show']);
        Route::get('lcs', [LcController::class, 'index']);
        Route::get('lcs/{lc}', [LcController::class, 'show']);
        Route::get('lcs/{lc}/permits/{permit}/link', [BtbLcController::class, 'permitLink']);
        Route::get('btb-lcs', [BtbLcController::class, 'index']);
        Route::get('btb-lcs/options', [BtbLcController::class, 'options']);
        Route::get('btb-lcs/{btb}', [BtbLcController::class, 'show']);
        Route::get('lc-amendments', [BtbLcController::class, 'waiting']);
        Route::get('inspections', [QcController::class, 'inspections']);
        Route::get('orders/{order}/quality', [QcController::class, 'orderQuality']);
        Route::get('inline', [InlineQcController::class, 'index']);
        Route::get('capas', [CapaController::class, 'index']);
        Route::get('capas/{capa}', [CapaController::class, 'show']);
        Route::get('qc/reports/{report}', [QcReportController::class, 'show'])->middleware('throttle:factory-reports');
        Route::get('incoming', [IncomingQcController::class, 'index']);
        Route::get('incoming/items', [IncomingQcController::class, 'items']);
        Route::get('incoming/suppliers', [IncomingQcController::class, 'suppliers']);
        Route::get('incoming/receipts', [IncomingQcController::class, 'receipts']);
        Route::get('incoming/roll-check', [IncomingQcController::class, 'rollCheck']);
        Route::get('incoming/{inspection}', [IncomingQcController::class, 'show']);
        Route::get('packing-lists', [PackingController::class, 'index']);
        Route::get('packing-lists/start', [PackingController::class, 'start']);
        Route::get('packing-lists/{list}', [PackingController::class, 'show']);
        Route::get('carton-types', [PackingController::class, 'cartonTypes']);

        // A scanner may fire fast: bundle scans have their own limit.
        Route::post('bundles/move', [ShopFloorController::class, 'moveBundle'])->middleware('throttle:factory-scans');
        Route::post('packing/scan', [PackingController::class, 'scan'])->middleware('throttle:factory-scans');

        Route::middleware('throttle:factory-writes')->group(function () {
            Route::post('stage-moves', [ShopFloorController::class, 'storeStageMove']);
            Route::post('stage-moves/{move}/void', [ShopFloorController::class, 'voidStageMove']);
            Route::post('downtimes', [ShopFloorController::class, 'storeDowntime']);
            Route::post('downtimes/{downtime}/end', [ShopFloorController::class, 'endDowntime']);
            Route::post('downtimes/{downtime}/void', [ShopFloorController::class, 'voidDowntime']);
            Route::post('downtime-reasons', [ShopFloorController::class, 'storeReason']);
            Route::patch('downtime-reasons/{reason}', [ShopFloorController::class, 'updateReason']);
            Route::post('job-orders', [JobOrderController::class, 'store']);
            Route::patch('job-orders/{job}', [JobOrderController::class, 'update']);
            Route::post('job-orders/{job}/send', [JobOrderController::class, 'send']);
            Route::post('job-orders/{job}/receive', [JobOrderController::class, 'receive']);
            Route::post('job-orders/{job}/moves/{move}/void', [JobOrderController::class, 'voidMove']);
            Route::post('job-orders/{job}/close', [JobOrderController::class, 'close']);
            Route::post('job-orders/{job}/cancel', [JobOrderController::class, 'cancel']);
            Route::post('job-orders/{job}/bill', [JobOrderController::class, 'bill']);
            Route::post('buyers', [SetupController::class, 'addBuyer']);
            Route::post('fields', [SetupController::class, 'storeField']);
            Route::patch('fields/{field}', [SetupController::class, 'updateField']);
            Route::post('attribute-sets', [ProductSetupController::class, 'storeAttributeSet']);
            Route::patch('attribute-sets/{set}', [ProductSetupController::class, 'updateAttributeSet']);
            Route::post('stage-templates', [ProductSetupController::class, 'storeStageTemplate']);
            Route::patch('stage-templates/{template}', [ProductSetupController::class, 'updateStageTemplate']);
            Route::put('terms', [ProductSetupController::class, 'saveTerms']);
            Route::post('presets/{preset}/apply', [ProductSetupController::class, 'applyPreset']);
            Route::post('styles', [StyleController::class, 'store']);
            Route::patch('styles/{style}', [StyleController::class, 'update']);
            Route::put('styles/{style}/bom', [StyleController::class, 'saveBom']);
            Route::post('orders', [OrderController::class, 'store']);
            Route::patch('orders/{order}', [OrderController::class, 'update']);
            Route::post('orders/{order}/confirm', [OrderController::class, 'confirm']);
            Route::post('orders/{order}/start', [OrderController::class, 'start']);
            Route::post('orders/{order}/ship', [OrderController::class, 'ship']);
            Route::post('orders/{order}/cancel', [OrderController::class, 'cancel']);
            Route::post('orders/{order}/issues', [FloorController::class, 'issue']);
            Route::post('orders/{order}/cuttings', [FloorController::class, 'cut']);
            Route::post('orders/{order}/cuttings/{cutting}/void', [FloorController::class, 'voidCutting']);
            Route::post('orders/{order}/cuttings/{cutting}/bundles', [CuttingRoomController::class, 'rebundle']);
            Route::post('orders/{order}/markers', [CuttingRoomController::class, 'storeMarker']);
            Route::patch('orders/{order}/markers/{marker}', [CuttingRoomController::class, 'updateMarker']);
            Route::post('orders/{order}/markers/{marker}/retire', [CuttingRoomController::class, 'retireMarker']);
            Route::post('orders/{order}/bundles/{bundle}/recut', [CuttingRoomController::class, 'recut']);
            Route::post('orders/{order}/receipts', [FloorController::class, 'receive']);
            Route::post('lines', [SewingController::class, 'storeLine']);
            Route::patch('lines/{line}', [SewingController::class, 'updateLine']);
            Route::post('outputs', [SewingController::class, 'storeOutput']);
            Route::post('line-days', [SewingController::class, 'saveDay']);
            Route::post('defect-types', [QcController::class, 'storeDefectType']);
            Route::post('piece-tickets', [PieceController::class, 'store']);
            Route::post('shipments', [ShipmentController::class, 'store']);
            Route::post('lcs', [LcController::class, 'store']);
            Route::patch('lcs/{lc}', [LcController::class, 'update']);
            Route::patch('shipments/{shipment}', [ShipmentController::class, 'update']);
            Route::post('shipments/{shipment}/ship', [ShipmentController::class, 'ship']);
            Route::post('piece-tickets/{ticket}/void', [PieceController::class, 'void']);
            Route::patch('defect-types/{type}', [QcController::class, 'updateDefectType']);
            Route::post('inspections', [QcController::class, 'storeInspection']);
            Route::post('inspections/{inspection}/void', [QcController::class, 'voidInspection']);
            Route::post('inline', [InlineQcController::class, 'store']);
            Route::post('packing-lists/preview', [PackingController::class, 'preview']);
            Route::post('packing-lists', [PackingController::class, 'store']);
            Route::patch('packing-lists/{list}', [PackingController::class, 'update']);
            Route::post('packing-lists/{list}/confirm', [PackingController::class, 'confirm']);
            Route::post('packing-lists/{list}/cancel', [PackingController::class, 'cancel']);
            Route::post('packing-lists/{list}/pallet', [PackingController::class, 'pallet']);
            Route::post('packing-lists/{list}/cartons/{carton}/unpack', [PackingController::class, 'unpack']);
            Route::post('carton-types', [PackingController::class, 'storeCartonType']);
            Route::post('btb-lcs', [BtbLcController::class, 'store']);
            Route::patch('btb-lcs/{btb}', [BtbLcController::class, 'update']);
            Route::post('btb-lcs/{btb}/accept', [BtbLcController::class, 'accept']);
            Route::post('btb-lcs/{btb}/pay', [BtbLcController::class, 'pay']);
            Route::post('btb-lcs/{btb}/close', [BtbLcController::class, 'close']);
            Route::post('btb-lcs/{btb}/cancel', [BtbLcController::class, 'cancel']);
            Route::post('btb-lcs/{btb}/amendments', [BtbLcController::class, 'amendBtb']);
            Route::post('lcs/{lc}/amendments', [BtbLcController::class, 'amendLc']);
            Route::post('lc-amendments/{amendment}/approve', [BtbLcController::class, 'approve']);
            Route::post('lc-amendments/{amendment}/reject', [BtbLcController::class, 'reject']);
            Route::post('lc-amendments/{amendment}/cancel', [BtbLcController::class, 'cancelAmendment']);
            Route::post('lcs/{lc}/permits', [BtbLcController::class, 'addPermit']);
            Route::delete('lcs/{lc}/permits/{permit}', [BtbLcController::class, 'removePermit']);
            Route::patch('carton-types/{type}', [PackingController::class, 'updateCartonType']);

            Route::post('capas', [CapaController::class, 'store']);
            Route::patch('capas/{capa}', [CapaController::class, 'update']);
            Route::post('capas/{capa}/done', [CapaController::class, 'done']);
            Route::post('capas/{capa}/close', [CapaController::class, 'close']);
            Route::post('capas/{capa}/reopen', [CapaController::class, 'reopen']);
            Route::post('capas/{capa}/cancel', [CapaController::class, 'cancel']);
            Route::post('inline/{check}/void', [InlineQcController::class, 'void']);
            Route::post('incoming', [IncomingQcController::class, 'store']);
            Route::post('incoming/{inspection}/decide', [IncomingQcController::class, 'decide']);
            Route::post('incoming/{inspection}/void', [IncomingQcController::class, 'void']);
            Route::put('styles/{style}/operations', [StyleController::class, 'saveOperations']);
            Route::post('outputs/{output}/void', [SewingController::class, 'voidOutput']);
        });
    });
