import fs from 'node:fs';
import {buildGeneral} from 'espo-extension-tools';

if (process.argv.includes('--all') || process.argv.includes('--install')) {
    if (!fs.existsSync('config.json')) {
        throw new Error('Create an ignored config.json with database.password and install.adminPassword before installing.');
    }

    const config = JSON.parse(fs.readFileSync('config.json', 'utf8'));
    if (typeof config.database?.password !== 'string' || !config.database.password ||
        typeof config.install?.adminPassword !== 'string' || !config.install.adminPassword) {
        throw new Error('Set database.password and install.adminPassword in config.json before installing.');
    }
}

buildGeneral();
