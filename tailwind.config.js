const colors = require("tailwindcss/colors")

// from tailwind youtube channel https://youtu.be/MAtaT8BZEAo?t=1023
const colorWithOpacity = (variableName) => {
  return ({ opacityValue }) => {
    if (opacityValue !== undefined) {
      // use standard syntax rgb (color / alpha) rgba is legacy
      // check https://developer.mozilla.org/en-US/docs/Web/CSS/color_value/rgb
      return `rgb(var(${variableName}) / ${opacityValue})`
    }
    return `rgb(var(${variableName}))`
  }
}

// Fixed tints of a theme colour: the palette names them, so no class uses an opacity modifier.
const colorTint = (variableName, alpha) => `rgb(var(${variableName}) / ${alpha})`

module.exports = {
  important: true,
  content: [
    "./assets/**/*.{js,vue}",
    "./public/main/**/*.{php,twig,tpl}",
    "./public/plugin/**/*.{php,twig,tpl}",
    "./src/CoreBundle/Resources/views/**/*.html.twig",
  ],
  theme: {
    colors: {
      primary: {
        DEFAULT: colorWithOpacity("--color-primary-base"),
        light: colorTint("--color-primary-base", 0.1),
        border: colorTint("--color-primary-base", 0.3),
        gradient: colorWithOpacity("--color-primary-gradient"),
        bgdisabled: "#fafafa",
        borderdisabled: "#e4e9ed",
        "button-text": colorWithOpacity("--color-primary-button-text"),
        "button-alternative-text": colorWithOpacity("--color-primary-button-alternative-text"),
      },
      secondary: {
        DEFAULT: colorWithOpacity("--color-secondary-base"),
        light: colorTint("--color-secondary-base", 0.1),
        border: colorTint("--color-secondary-base", 0.3),
        gradient: colorWithOpacity("--color-secondary-gradient"),
        bgdisabled: "#e4e9ed",
        hover: "#d35e0f",
        "button-text": colorWithOpacity("--color-secondary-button-text"),
      },
      tertiary: {
        DEFAULT: colorWithOpacity("--color-tertiary-base"),
        light: colorTint("--color-tertiary-base", 0.1),
        border: colorTint("--color-tertiary-base", 0.3),
        gradient: colorWithOpacity("--color-tertiary-gradient"),
        "button-text": colorWithOpacity("--color-tertiary-button-text"),
      },
      gray: {
        5: "rgba(250, 250, 250, 0.5)",
        10: "#fafafa",
        15: "#f7f8f9",
        20: "#edf0f2",
        25: "#e4e9ed",
        30: "rgba(0, 0, 0, 0.12)",
        50: "#a2a6b0",
        90: "#333333",
      },
      support: {
        1: "rgba(46, 117, 163, 0.08)",
        2: "#f5f8fa",
        3: "rgba(46, 117, 163, 0.5)",
        4: "#244d67",
        5: "#e06410",
        6: "#faf7f5",
      },
      success: {
        DEFAULT: colorWithOpacity("--color-success-base"),
        light: colorTint("--color-success-base", 0.1),
        border: colorTint("--color-success-base", 0.3),
        gradient: colorWithOpacity("--color-success-gradient"),
        "button-text": colorWithOpacity("--color-success-button-text"),
      },
      info: {
        DEFAULT: colorWithOpacity("--color-info-base"),
        light: colorTint("--color-info-base", 0.1),
        border: colorTint("--color-info-base", 0.3),
        gradient: colorWithOpacity("--color-info-gradient"),
        "button-text": colorWithOpacity("--color-info-button-text"),
      },
      warning: {
        DEFAULT: colorWithOpacity("--color-warning-base"),
        light: colorTint("--color-warning-base", 0.1),
        border: colorTint("--color-warning-base", 0.3),
        gradient: colorWithOpacity("--color-warning-gradient"),
        "button-text": colorWithOpacity("--color-warning-button-text"),
      },
      danger: {
        DEFAULT: colorWithOpacity("--color-danger-base"),
        light: colorTint("--color-danger-base", 0.1),
        border: colorTint("--color-danger-base", 0.3),
        gradient: colorWithOpacity("--color-danger-gradient"),
        "button-text": colorWithOpacity("--color-danger-button-text"),
      },
      // error is used in some places in css to this is the same color as danger DEFAULT
      error: colorWithOpacity("--color-danger-base"),

      form: colorWithOpacity("--color-form-base"),

      // Veil behind dialogs and over content that is not available.
      overlay: "rgba(0, 0, 0, 0.12)",

      white: colors.white,
      black: colors.black,
      transparent: colors.transparent,
      current: colors.current,

      fontdisabled: "#a2a6b0",
    },
    extend: {
      fontFamily: {
        sans: ["Helvetica Neue", "Helvetica", "Arial", "sans-serif"],
      },
      fontSize: {
        "body-1": ["1rem", "1.5rem"],
        "body-2": ["0.875rem", "1rem"],
        caption: ["0.8125rem", "1rem"],
        tiny: ["0.6875rem", "1rem"],
      },
      boxShadow: {
        xl: "0 4px 12px 0 rgb(0, 0, 0, 0.2)",
      },
    },
  },
  corePlugins: {
    aspectRatio: true,
  },
  plugins: [require("@tailwindcss/forms"), require("@tailwindcss/typography")],
}
