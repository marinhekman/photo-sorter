const path = require('path');

module.exports = {
    entry:  './assets/app.js',
    output: {
        path:     path.resolve(__dirname, 'public/build'),
        filename: 'app.js',
    },
    resolve: {
        extensions: ['.js'],
    },
};
