const { createGlobPatternsForDependencies } = require('@nx/react/tailwind');
const { join } = require('path');
const colors = require('tailwindcss/colors');
const defaultTheme = require('tailwindcss/defaultTheme');

/** @type {import('tailwindcss').Config} */
module.exports = {
  content: [
    join(
      __dirname,
      '{src,pages,components,app}/**/*!(*.stories|*.spec).{ts,tsx,html}'
    ),
    join(__dirname, '../../libs/**/*.{js,ts,jsx,tsx}'),
    ...createGlobPatternsForDependencies(__dirname),
  ],
  theme: {
    extend: {
      margin: {
        '-4': '-1rem',
      },
      fontFamily: {
        sans: ['Catamaran', 'sans-serif'],
        handwriting: ['Pacifico', 'Catamaran', 'sans-serif'],
      },
      colors: {
        gray: colors.neutral,
        primary: {
          DEFAULT: '#FF8030',
          50: '#FFF1E8',
          100: '#FFE4D3',
          200: '#FFCBAB',
          300: '#FFB282',
          400: '#FF9959',
          500: '#FF8030',
          600: '#FB6101',
          700: '#C94E00',
          800: '#963A00',
          900: '#632600',
        },
      },
    },
    screens: {
      xs: '475px',
      ...defaultTheme.screens,
      print: { raw: 'print' },
    },
  },
  plugins: [],
};
