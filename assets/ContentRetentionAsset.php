<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\contentRetention\assets;

use humhub\components\assets\AssetBundle;

/**
 * Script and styles of the pages of the module.
 */
class ContentRetentionAsset extends AssetBundle
{
    public $sourcePath = '@content-retention/resources';

    public $js = ['js/humhub.contentRetention.js'];

    public $css = ['css/content-retention.css'];
}
