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

// Darker shade of a theme colour, for the hover of its buttons. It always darkens, so white text stays readable.
const colorShade = (variableName, percent) => `color-mix(in srgb, rgb(var(${variableName})) ${percent}%, black)`

// The design uses these two support colours as the hover of primary and secondary.
const primaryShade = `var(--color-support-4, ${colorShade("--color-primary-base", 70)})`
const secondaryShade = `var(--color-support-5, ${colorShade("--color-secondary-base", 88)})`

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
        border: colorTint("--color-primary-base", 0.3),
        hover: primaryShade,
        // End of the gradients that start in primary. Not a hover colour.
        gradient: "color-mix(in srgb, rgb(var(--color-primary-base)) 54%, white)",
        bgdisabled: "#fafafa",
        borderdisabled: "#e4e9ed",
        "button-text": colorWithOpacity("--color-primary-button-text"),
        "button-alternative-text": colorWithOpacity("--color-primary-button-alternative-text"),
      },
      secondary: {
        DEFAULT: colorWithOpacity("--color-secondary-base"),
        border: colorTint("--color-secondary-base", 0.3),
        bgdisabled: "#e4e9ed",
        hover: secondaryShade,
        "button-text": colorWithOpacity("--color-secondary-button-text"),
      },
      tertiary: {
        DEFAULT: colorWithOpacity("--color-tertiary-base"),
        hover: colorShade("--color-tertiary-base", 70),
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
      // Variants of primary (1 to 4) and secondary (5 to 8). The fallback serves the themes whose
      // colors.css does not declare them: saving a theme in the administration rewrites that file.
      support: {
        1: "var(--color-support-1, rgb(var(--color-primary-base) / 0.08))",
        2: "var(--color-support-2, color-mix(in srgb, rgb(var(--color-primary-base)) 5%, white))",
        3: "var(--color-support-3, rgb(var(--color-primary-base) / 0.5))",
        4: primaryShade,
        5: secondaryShade,
        6: "var(--color-support-6, color-mix(in srgb, rgb(var(--color-secondary-base)) 3%, white))",
        7: "var(--color-support-7, rgb(var(--color-secondary-base) / 0.5))",
        8: "var(--color-support-8, rgb(var(--color-secondary-base) / 0.08))",
      },
      success: {
        DEFAULT: colorWithOpacity("--color-success-base"),
        border: colorTint("--color-success-base", 0.3),
        hover: colorShade("--color-success-base", 88),
        "button-text": colorWithOpacity("--color-success-button-text"),
      },
      info: {
        DEFAULT: colorWithOpacity("--color-info-base"),
        border: colorTint("--color-info-base", 0.3),
        hover: colorShade("--color-info-base", 88),
        "button-text": colorWithOpacity("--color-info-button-text"),
      },
      warning: {
        DEFAULT: colorWithOpacity("--color-warning-base"),
        border: colorTint("--color-warning-base", 0.3),
        hover: colorShade("--color-warning-base", 88),
        "button-text": colorWithOpacity("--color-warning-button-text"),
      },
      danger: {
        DEFAULT: colorWithOpacity("--color-danger-base"),
        border: colorTint("--color-danger-base", 0.3),
        // Background of a filled field with an error. Same fallback rule as the support colours.
        field: "var(--color-danger-field, color-mix(in srgb, rgb(var(--color-danger-base)) 12%, white))",
        hover: colorShade("--color-danger-base", 88),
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
