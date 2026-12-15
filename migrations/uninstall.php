<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Drops the tables of the module. The module never changes the state of a
 * content except through the normal deletion of HumHub, so nothing has to
 * be put back.
 */
class uninstall extends Migration
{
    public function up()
    {
        $this->safeDropTable('content_retention_check');
        $this->safeDropTable('content_retention_run');
        $this->safeDropTable('content_retention_item');
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";

        return false;
    }
}
