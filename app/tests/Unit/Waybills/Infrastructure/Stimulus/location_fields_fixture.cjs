const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.resolve(__dirname, '../../../../../assets');
const source = fs.readFileSync(path.join(assets, 'controllers/location_fields_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.join(assets, 'location_address.js'), 'utf8').replaceAll('export ', ''))
    .replace("import { updateLocationCard } from '../location_card.js';", 'function updateLocationCard() {}')
    .replace('export default class extends Controller', 'class LocationFields extends Controller');
const LocationFields = vm.runInNewContext(`${source}\nLocationFields;`, { Event });

module.exports = function addressFields(owner) {
    const fields = new LocationFields();
    for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
        Object.defineProperty(fields, `${field}Target`, { get: () => owner[`${field}Target`] });
        Object.defineProperty(fields, `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`, { get: () => !!owner[`${field}Target`] });
    }
    return fields;
};
