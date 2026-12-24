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
      // Variants of primary (1 to 4) and secondary (5 and 6). The fallback serves the themes whose
      // colors.css does not declare them: saving a theme in the administration rewrites that file.
      support: {
        1: "var(--color-support-1, rgb(var(--color-primary-base) / 0.08))",
        2: "var(--color-support-2, color-mix(in srgb, rgb(var(--color-primary-base)) 5%, white))",
        3: "var(--color-support-3, rgb(var(--color-primary-base) / 0.5))",
        4: "var(--color-support-4, color-mix(in srgb, rgb(var(--color-primary-base)) 70%, black))",
        5: "var(--color-support-5, color-mix(in srgb, rgb(var(--color-secondary-base)) 88%, black))",
        6: "var(--color-support-6, color-mix(in srgb, rgb(var(--color-secondary-base)) 3%, white))",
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
