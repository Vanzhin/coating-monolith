# Подсказки DaData

Внедрите `App\Shared\Application\DaData\DaDataServiceInterface` через конструктор потребителя. Symfony уже знает реализацию. Пользователь, сессия и входящий HTTP-запрос не нужны.

```php
public function __construct(private readonly DaDataServiceInterface $daData)
{
}
```

## Поиск

Передайте непустую строку UTF-8 до 300 символов и, при необходимости, число вариантов от 1 до 20 (по умолчанию 10). Поиск идёт по всем странам.

```php
$result = $this->daData->suggestAddress($query);

if (!$result->isSuccess()) {
    $error = $result->getError(); // ServiceError: message и необязательный code
} elseif ($result->getBody()->isEmpty()) {
    // Запрос выполнен, совпадений нет.
} else {
    foreach ($result->getBody() as $suggestion) {
        $label = $suggestion->value;
        $city = $suggestion->data->city?->name;
    }
}
```

При успехе `getBody()` возвращает `AddressSuggestionCollection`, а `getError()` — `null`. При ошибке тело равно `null`. Для ошибок вызова `try/catch` не нужен. Например, без `DADATA_API_TOKEN` корректный запрос вернёт ошибку без обращения к сети. Не записывайте запрос, подсказки и ключ в журнал.

## Уточнение выбора

После выбора передайте `unrestrictedValue` выбранной подсказки без изменений. Это отдельный запрос с `count: 1`, а не автоматическая загрузка деталей.

```php
$details = $this->daData->suggestAddress($selected->unrestrictedValue, count: 1);
if ($details->isSuccess()) {
    $candidate = $details->getBody()->first(); // null, если совпадений нет
} else {
    $error = $details->getError();
}
```

Части адреса могут отсутствовать. `data->unmappedParts` перечисляет имена частей, которые не удалось перенести в DTO. Пустой список не гарантирует полноту адреса.

`data->latitude` и `data->longitude` — необязательные числа `float`. Каждая координата разбирается независимо: отсутствующее, повреждённое, бесконечное или выходящее за допустимый диапазон значение становится `null`. Потребитель, которому нужна пара, должен проверить оба поля. Координаты могут относиться к улице, если дом ещё не выбран, и не подтверждают точное положение дома. `qc_geo` не передаётся.

## Поиск предприятий

`suggestParty()` возвращает самостоятельный результат `SuggestPartyResult`, а не точки маршрута. При успехе `getBody()` — `PartySuggestionCollection`; пустая коллекция означает, что совпадений нет. При ошибке `getBody()` равен `null`, а `getError()` содержит `ServiceError`. Правила длины строки и числа результатов такие же, как у `suggestAddress()`.

```php
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestOptions;

$result = $this->daData->suggestParty(
    'славянка челябинск',
    options: new PartySuggestOptions(statuses: [PartyStatus::Active]),
);

if ($result->isSuccess()) {
    foreach ($result->getBody() as $party) {
        $name = $party->value;                  // ?string
        $address = $party->address?->value;     // ?string
        $city = $party->address?->data?->city;  // ?AddressPart
    }
}
```

Каждый `PartySuggestion` содержит nullable `value`, `unrestrictedValue` и `address`. У `PartyAddress` nullable `value`, `unrestrictedValue` и `data` (`AddressData`); адрес и название могут отсутствовать или быть пустыми строками. Разбор координат и адресных полей общий с адресными подсказками. Сервис не решает, достаточно ли этих данных для конкретной формы. Адрес организации — справочный адрес DaData, не гарантия адреса склада или въезда; для ИП может быть указан только город.

Без `PartySuggestOptions` фильтры не отправляются. Потребитель самостоятельно задаёт нужные поля:

| Поле `PartySuggestOptions` | Тип | Параметр DaData |
|---|---|---|
| `type` | `?PartyType` (`Legal`, `Individual`) | `type` |
| `statuses` | список `PartyStatus` | `status` |
| `branchTypes` | список `PartyBranchType` | `branch_type` |
| `okved` | `StringCollection` кодов ОКВЭД | `okved` |
| `locations` | `StringCollection` кодов КЛАДР | `locations` |
| `locationsBoost` | `StringCollection` кодов КЛАДР для приоритета | `locations_boost` |

Пустые коллекции не отправляются. В каждом из `locations` и `locationsBoost` допускается до 10 кодов; они передаются как объекты `{"kladr_id": "…"}`. Некорректный запрос или превышение лимита возвращает ошибку до HTTP-запроса. Один вызов `suggestParty()` — одно обращение к DaData без учёта повторов; запрос не повторяется с изменёнными фильтрами.

## Как добавить операцию Suggestions

1. Сверьте хост, авторизацию, тариф, лимиты и правила повторов. Если они отличаются, сначала согласуйте подключение. Не отправляйте ключ Suggestions на другой хост.
2. Добавьте именованный метод в порт, `DaDataService` и тестовые двойники. Опишите отдельные DTO и результат с `ServiceResultInterface`, конкретным типом тела и общим `ServiceError`.
3. В адаптере передайте фиксированный путь и параметры в `postJson()`, ответ разберите отдельным mapper. Переиспользуйте HTTP-клиент, лимитер, повторы и аудит. Проверьте обе операции с mock-транспортом.
