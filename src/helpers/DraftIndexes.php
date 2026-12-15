<?php
namespace verbb\events\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\NestedElementManager;
use craft\helpers\Cp;
use craft\helpers\Html;

/**
 * Lists the live element's tickets or purchased tickets on a draft's edit page, read-only.
 *
 * Craft's nested element manager points its index at the draft after each autosave, which would empty these panels on
 * the next sort, page or search, as tickets and purchased tickets only belong to the live element. This renders the
 * same embedded index without the manager, so the live element's ID stays in its criteria.
 */
final class DraftIndexes
{
    // Static Methods
    // =========================================================================

    public static function indexHtml(string $elementType, NestedElementManager $manager, ElementInterface $owner): string
    {
        $view = Craft::$app->getView();

        // Mirror the settings the manager would give its index, so the panel looks and sorts the same as on the live
        // element, and keeps the same stored view.
        return $view->namespaceInputs(fn() => Cp::elementIndexHtml($elementType, [
            'context' => 'embedded-index',
            'id' => sprintf('element-index-%s', mt_rand()),
            'showSiteMenu' => false,
            'sources' => false,
            'jsSettings' => [
                'actions' => [],
                'allowedViewModes' => ['table'],
                'batchSize' => 50,
                'canHaveDrafts' => $elementType::hasDrafts(),
                'criteria' => array_merge([$manager->ownerIdParam => $owner->id], $manager->criteria),
                'showHeaderColumn' => true,
                'static' => true,
                'storageKey' => sprintf('%s:%s', $owner::class, $manager->attribute),
            ],
        ]), Html::id($manager->attribute));
    }
}
