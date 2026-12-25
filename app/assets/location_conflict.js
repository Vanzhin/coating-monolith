const conflictFields = [
    ['country', 'Страна'], ['cityType', 'Тип населённого пункта'], ['city', 'Населённый пункт'],
    ['streetType', 'Тип улицы'], ['street', 'Улица'], ['house', 'Дом'],
    ['enterprise', 'Предприятие'], ['latitude', 'Широта'], ['longitude', 'Долгота'],
];

export function conflictValues(location, includeDistance = false) {
    return [...conflictFields, ...(includeDistance ? [['distance', 'Расстояние до базы, км']] : [])]
        .map(([key, label]) => `${label}: ${location[key] === null || location[key] === undefined || location[key] === '' ? 'не указано' : location[key]}`)
        .join('\n');
}
