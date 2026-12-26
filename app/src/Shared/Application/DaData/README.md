# Адресные подсказки DaData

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

## Как добавить операцию Suggestions

1. Сверьте хост, авторизацию, тариф, лимиты и правила повторов. Если они отличаются, сначала согласуйте подключение. Не отправляйте ключ Suggestions на другой хост.
2. Добавьте именованный метод в порт, `DaDataService` и тестовые двойники. Опишите отдельные DTO и результат с `ServiceResultInterface`, конкретным типом тела и общим `ServiceError`.
3. В адаптере передайте фиксированный путь и параметры в `postJson()`, ответ разберите отдельным mapper. Переиспользуйте HTTP-клиент, лимитер, повторы и аудит. Проверьте обе операции с mock-транспортом.
