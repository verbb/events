<?php
namespace verbb\events\elements\traits;

use Craft;

trait IntegerInputTrait
{
    // Properties
    // =========================================================================

    private array $_invalidIntegerInputs = [];


    // Public Methods
    // =========================================================================

    public function validateIntegerInput(string $attribute): void
    {
        if (isset($this->_invalidIntegerInputs[$attribute])) {
            $this->addError($attribute, Craft::t('yii', '{attribute} must be an integer.', [
                'attribute' => $this->getAttributeLabel($attribute),
            ]));
        }
    }


    // Protected Methods
    // =========================================================================

    protected function captureIntegerInputs(array $values, array $attributes): void
    {
        // Integer properties are typecast as they're set, so text such as "1,000" or "unlimited" would otherwise be
        // saved as a different number without a validation error
        foreach ($attributes as $attribute) {
            if (!array_key_exists($attribute, $values)) {
                continue;
            }

            $value = $values[$attribute];

            if (is_string($value) && trim($value) !== '' && !preg_match('/^\s*[+-]?\d+\s*$/', $value)) {
                $this->_invalidIntegerInputs[$attribute] = true;
            } else {
                unset($this->_invalidIntegerInputs[$attribute]);
            }
        }
    }
}
