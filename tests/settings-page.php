<?php
/** Loads the settings section like the admin does and checks that every field has a label and a working source. */
declare(strict_types=1);

require getcwd() . '/app/bootstrap.php';
$om = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
$om->configure($om->get(\Magento\Framework\App\ObjectManager\ConfigLoader::class)->load('adminhtml'));
$section = $om->get(\Magento\Config\Model\Config\Structure::class)->getElement('springedge_sms');
$groups = $fields = 0;
foreach ($section->getChildren() as $group) {
    $groups++;
    foreach ($group->getChildren() as $field) {
        $fields++;
        if ((string)$field->getLabel() === '' || ($field->hasSourceModel() && !$field->getOptions())) {
            echo 'FAIL ' . $field->getPath() . "\n";
            exit(1);
        }
    }
}
echo "$groups groups, $fields fields\n";
exit($groups === 10 && $fields === 53 ? 0 : 1);
