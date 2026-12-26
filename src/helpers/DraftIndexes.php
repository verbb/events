<?php
namespace verbb\events\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\elements\NestedElementManager;
use craft\helpers\Cp;
use craft\helpers\Html;

/**
 * Lists the live element's tickets or purchased tickets on the edit pages of the live element and its drafts.
 *
 * Craft's nested element manager points its index at the draft after each autosave, which would empty these panels on
 * the next sort, page or search, as tickets and purchased tickets only belong to the live element.
 */
final class DraftIndexes
{
    // Static Methods
    // =========================================================================

    /**
     * Returns the manager's own index for a live element, which keeps listing the live element's elements once an
     * autosave has created a draft.
     */
    public static function liveIndexHtml(NestedElementManager $manager, ElementInterface $owner, array $config = []): string
    {
        $view = Craft::$app->getView();
        $html = $manager->getIndexHtml($owner, $config);

        // An unsaved element has no index yet
        if (!$owner->id) {
            return $html;
        }

        // The manager adds its own update handler just before `afterInit`, so this one runs after it
        $view->registerJsWithVars(fn($id, $ownerIdParam, $ownerId) => <<<JS
(() => {
    const manager = $('#' + $id).data('nestedElementManager');

    manager?.on('afterInit', () => {
        manager.elementEditor?.on('update', () => {
            manager.elementIndex.settings.criteria[$ownerIdParam] = $ownerId;
        });
    });
})();
JS, [
            $view->namespaceInputId(Html::parseTagAttributes($html)['id']),
            $manager->ownerIdParam,
            $owner->id,
        ]);

        return $html;
    }

    /**
     * Returns a read-only index of the live element's elements for a draft. It has no manager, so the live element's ID
     * stays in its criteria.
     */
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
