<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$interval = $arResult['REQUEST_INTERVAL'] ?? null;
$cars = $arResult['CARS'] ?? [];
?>
<div>
    <?php if ($interval): ?>
        <div>
            Запрос: с
            <strong><?=htmlspecialcharsbx($interval['FROM']->toString()); ?></strong>
            по
            <strong><?=htmlspecialcharsbx($interval['TO']->toString()); ?></strong>
        </div>
    <?php endif; ?>

    <?php if (empty($cars)): ?>
        <div>
            Нет свободных автомобилей на выбранный период.
        </div>
    <?php else: ?>
        <ul>
            <?php foreach ($cars as $car): ?>
                <li>
                    <div>
                        <?=htmlspecialcharsbx($car['NAME']); ?>
                        <?php if (!empty($car['STATE_NUMBER'])): ?>
                            <span>
                                <?=htmlspecialcharsbx($car['STATE_NUMBER']); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($car['MODEL'])): ?>
                        <div >
                            Модель: <?=htmlspecialcharsbx($car['MODEL']); ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($car['CAR_DRIVER'])): ?>
                        <div>
                            Водитель: <?=htmlspecialcharsbx($car['CAR_DRIVER']); ?>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

