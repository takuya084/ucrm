const defaultTheme = require('tailwindcss/defaultTheme');

/** @type {import('tailwindcss').Config} */
module.exports = {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['"Noto Sans JP"', ...defaultTheme.fontFamily.sans],
            },
            colors: {
                primary: {
                    50: '#f0f9f2',
                    100: '#dcf2e3',
                    200: '#b4dfc1',
                    300: '#7fbe94',
                    400: '#4ca67a',
                    500: '#23805b',
                    600: '#126649',
                    700: '#10553e',
                    800: '#164634',
                    900: '#12382c',
                },
            },
        },
    },

    plugins: [require('@tailwindcss/forms')],
};
