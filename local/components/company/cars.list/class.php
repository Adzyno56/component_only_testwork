<?php
use Bitrix\Highloadblock as HL;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Iblock\ElementTable;
use Bitrix\Iblock\IblockTable;
use Bitrix\Iblock\Iblock;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

class CompanyAvailableCarsComponent extends CBitrixComponent
{
    protected Context $context;

    // Консты обычно выносятся в отдельный файл
    const CARS_IBLOCK_CODE = 'cars';
    const RESERV_HL_CODE = 'CarReservationList';
    const EMPLOYEE_POSITION_HL_CODE = 'EmployeePosition';
    const CAR_MODELS_HL_CODE = 'CarModelsList';
    const CAR_RESERVATION_CODE = 'CarReservationList';

    public function onPrepareComponentParams($params)
    {
        $params['CACHE_TIME'] = (int)($params['CACHE_TIME'] ?? 3600);
        return parent::onPrepareComponentParams($params);
    }

    public function executeComponent()
    {
        global $USER;

        if (!is_object($USER) || !$USER->IsAuthorized()) {
            ShowError('Необходимо авторизоваться.');
            return;
        }

        $this->context = Context::getCurrent();

        try {
            $this->checkModules();
            $interval = $this->resolveInterval();
            $userData = $this->getCurrentUser((int)$USER->GetID());
            $positionId = $userData['UF_POSITION'];
            if ($positionId <= 0) {
                throw new ArgumentException('Для сотрудника не заполнено поле должности.');
            }

            $categoryIds = $this->getAllowedCategoryIds($positionId);
            if (empty($categoryIds)) {
                throw new SystemException('Для вашей должности не настроены доступные категории автомобилей.');
            }

            $modelsIds = $this->getAllowedModelXmlIds($categoryIds);
            if (empty($modelsIds)) {
                throw new SystemException('Для вашей должности не настроены доступные модели автомобилей.');
            }

            $cacheKey = [
                $USER->GetID(),
                $interval['FROM'],
                $interval['TO'],
                implode(',', $categoryIds),
            ];

            if ($this->StartResultCache($this->arParams['CACHE_TIME'], $cacheKey)) {
                $cars = $this->getCarsList($modelsIds);
                if ($cars) {
                    $resCarIds = $this->detectReservCars(array_column($cars, 'ID'), $interval['FROM'], $interval['TO']);
                    if ($resCarIds) {
                        $cars = array_filter($cars, fn($car) => !in_array($car['ID'], $resCarIds, true));
                    }
                }

                $this->arResult = [
                    'REQUEST_INTERVAL' => [
                        'FROM' => $interval['FROM'],
                        'TO' => $interval['TO'],
                    ],
                    'CARS' => array_values($cars),
                ];

                $this->includeComponentTemplate();
            }
        } catch (\Throwable $exception) {
            $this->AbortResultCache();
            ShowError($exception->getMessage());
        }
    }

    /**
     * @return void
     * @throws SystemException
     * @throws LoaderException
     */
    private function checkModules(): void
    {
        if (!Loader::includeModule('iblock')) {
            throw new SystemException('Модуль Информационных блоков недоступен.');
        }

        if (!Loader::includeModule('highloadblock')) {
            throw new SystemException('Модуль Highload-блоков недоступен.');
        }
    }

    /**
     * Получение и обработка диапазона бронирования
     * @throws ArgumentException
     */
    private function resolveInterval(): array
    {
        $request = $this->context->getRequest();
        $fromRaw = (string)$request->get('from');
        $toRaw = (string)$request->get('to');

        if ($fromRaw === '' || $toRaw === '') {
            throw new ArgumentException('Необходимо передать параметры from и to в запросе.');
        }

        $from = $this->convertDateTime($fromRaw);
        $to = $this->convertDateTime($toRaw);

        if ($from >= $to) {
            throw new ArgumentException('Дата окончания должна быть больше даты начала.');
        }

        return [
            'FROM' => $from,
            'TO' => $to,
        ];
    }

    private function convertDateTime(string $value): ?DateTime
    {
        $timestamp = strtotime($value);
        return $timestamp ? DateTime::createFromTimestamp($timestamp) : null;
    }

    private function getCurrentUser(int $userId): array
    {
        $result = UserTable::getList([
            'filter' => [
                'ID' => $userId
            ],
            'select' => ['ID', 'UF_POSITION']
        ])->Fetch();
        if (!$result) {
            throw new SystemException('Не удалось загрузить данные пользователя.');
        }

        return $result;
    }

    /**
     * Получение разрешенных категорий комфорта для должности
     * @param int $positionId
     * @return array
     * @throws ArgumentException
     * @throws ObjectPropertyException
     * @throws SystemException
     */
    private function getAllowedCategoryIds(int $positionId): array
    {
        $hlID = self::getHLBlockIdByCode(self::EMPLOYEE_POSITION_HL_CODE);
        $hlDataClass = $this->compileHlDataClass($hlID);
        $rows = $hlDataClass::getList([
            'filter' => ['ID' => $positionId],
            'select' => ['UF_CAR_COMFORT_CATEGORY'],
        ]);

        $categoryIds = [];
        while ($row = $rows->fetch()) {
            $value = $row['UF_CAR_COMFORT_CATEGORY'];
            if (is_array($value)) {
                foreach ($value as $item) {
                    $categoryIds[] = (int)$item;
                }
            } else {
                $categoryIds[] = (int)$value;
            }
        }

        return array_unique($categoryIds);
    }

    /**
     * Получение разрешенных моделей по категориям комфорта
     * @param int|array $categoryIds
     * @return array
     * @throws ArgumentException
     * @throws ObjectPropertyException
     * @throws SystemException
     */
    private function getAllowedModelXmlIds(int|array $categoryIds): array
    {
        $hlID = self::getHLBlockIdByCode(self::CAR_MODELS_HL_CODE);
        $hlDataClass = $this->compileHlDataClass($hlID);
        $rows = $hlDataClass::getList([
            'filter' => ['UF_COMFORT_CATEGORY' => $categoryIds],
            'select' => ['ID', 'UF_XML_ID'],
        ]);

        $modelsXmlIds = [];
        while ($row = $rows->fetch()) {
            $modelsXmlIds[$row['ID']] = $row['UF_XML_ID'];
        }

        return array_unique($modelsXmlIds);
    }

    /**
     * Получение списка машин по разрешенным моделям пользователя
     * @throws ObjectPropertyException
     * @throws SystemException
     * @throws ArgumentException
     */
    private function getCarsList(array $modelsXmlIds): array
    {
        $iblockId = self::getIBlockIdByCode(self::CARS_IBLOCK_CODE);
        $iblockClass = Iblock::wakeUp($iblockId)->getEntityDataClass($iblockId);

        $cars = $iblockClass::getList([
            'select' => [
                'ID',
                'NAME',
                'MODEL' => 'CAR_MODEL.VALUE',
                'CAR_DRIVER' =>'DRIVER.VALUE',
            ],
            'filter' => [
                '=ACTIVE' => 'Y',
                'CAR_MODEL.VALUE' => $modelsXmlIds
            ],
            'order' => [
                'ID' => 'ASC',
            ],
        ])->fetchAll();

        return $cars ?? [];
    }

    /**
     * Проверка занятых автомобилей
     * @throws ObjectPropertyException
     * @throws SystemException
     * @throws ArgumentException
     */
    private function detectReservCars(array $carIds, DateTime $from, DateTime $to): array
    {
        if (empty($carIds)) {
            return [];
        }

        $hlID = self::getHLBlockIdByCode(self::CAR_RESERVATION_CODE);
        $hlDataClass = $this->compileHlDataClass($hlID);

        $rows = $hlDataClass::getList([
            'filter' => [
                'UF_CAR' => $carIds,
                '>UF_TO' => $from,
                '<UF_FROM' => $to
            ],
            'select' => ['UF_CAR'],
        ])->fetchAll();

        return array_column(array_unique($rows), 'UF_CAR');
    }

    /**
     * @throws ArgumentException
     * @throws ObjectPropertyException
     * @throws SystemException
     */
    private function compileHlDataClass(int $hlId): string
    {
        if ($hlId <= 0) {
            throw new ArgumentException('Не указан идентификатор highload-блока.');
        }

        $hlBlock = HL\HighloadBlockTable::getById($hlId)->fetch();
        if (!$hlBlock) {
            throw new SystemException('Highload-блок не найден: ' . $hlId);
        }

        return HL\HighloadBlockTable::compileEntity($hlBlock)->getDataClass();
    }

    private static function getHLBlockIdByCode(string $hlBlockCode) : int
    {
        static $mapHLBlocks;
        if (!isset($mapHLBlocks)) {
            $obRes = HL\HighloadBlockTable::getList([
                'select' => ['ID', 'CODE' => 'NAME'],
                'cache' => ['ttl' => 3600],
            ]);
            while ($arFields = $obRes->fetch()) {
                $mapHLBlocks[$arFields['CODE']] = (int)$arFields['ID'];
            }
        }

        return $mapHLBlocks[$hlBlockCode] ?? 0;
    }

    private static function getIBlockIdByCode(string $iblockCode, string $type = 'company') : int
    {
        static $mapIBlocks;

        if (!isset($mapIBlocks)) {
            $mapIBlocks = [];
            $dbRes = IblockTable::getList([
                'select' => ['ID', 'IBLOCK_TYPE_ID', 'CODE'],
                'cache' => ['ttl' => 3600],
            ]);
            while ($arFields = $dbRes->fetch()) {
                $iBlockId = (int)$arFields['ID'];
                if ($iBlockId < 1) {
                    continue;
                }

                $mapIBlocks[$arFields['IBLOCK_TYPE_ID']][$arFields['CODE']] = (int)$arFields['ID'];
            }
        }

        if (!array_key_exists($type, $mapIBlocks)) {
            return 0;
        }

        return $mapIBlocks[$type][$iblockCode] ?? 0;
    }
}

