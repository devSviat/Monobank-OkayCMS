<?php

namespace Okay\Modules\Sviat\Monobank\Init;

use Okay\Core\Modules\AbstractInit;
use Okay\Core\Modules\EntityField;
use Okay\Modules\Sviat\Monobank\Entities\InvoicesEntity;

class Init extends AbstractInit
{
    public function install(): void
    {
        $this->setModuleType(MODULE_TYPE_PAYMENT);
        $this->setBackendMainController('SettingsAdmin');
    }

    public function init(): void
    {
        // addBackendControllerPermission() registers the permission itself — no separate addPermission() needed.
        $this->registerBackendController('SettingsAdmin');
        $this->addBackendControllerPermission('SettingsAdmin', 'sviat__monobank');
    }

    /** Виконується й на чистому встановленні, тож таблиця створюється лише тут, не в install(). */
    public function update_1_2_0(): void
    {
        $this->migrateEntityTable(InvoicesEntity::class, [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            new EntityField('order_id')->setTypeInt(11, false)->setIndex(),
            new EntityField('invoice_id')->setTypeVarchar(64, false)->setIndexUnique(),
            new EntityField('page_url')->setTypeVarchar(255, false),
            new EntityField('amount')->setTypeInt(11, false),
            new EntityField('created')->setTypeDatetime(false),
            new EntityField('paid')->setTypeTinyInt(1, false)->setDefault(0),
        ]);
    }
}
