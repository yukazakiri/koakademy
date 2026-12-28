import starlight from "@astrojs/starlight";
import { defineConfig } from "astro/config";
import sidebar from "./navigation.json" with { type: "json" };

export default defineConfig({
    // The standalone marketing website can build the same docs at its own origin.
    site: process.env.KOAKADEMY_DOCS_SITE || "https://yukazakiri.github.io",
    base: "/koakademy",
    integrations: [
        starlight({
            title: "KoAkademy",
            description: "Developer, operator, and user documentation for KoAkademy.",
            favicon: "/favicon.ico",
            logo: {
                src: "./public/logo.png",
                alt: "KoAkademy",
            },
            head: [
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon.ico", sizes: "any" } },
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon.svg", type: "image/svg+xml" } },
                { tag: "link", attrs: { rel: "icon", href: "/koakademy/favicon-96x96.png", type: "image/png", sizes: "96x96" } },
                { tag: "link", attrs: { rel: "apple-touch-icon", href: "/koakademy/favicon-96x96.png" } },
            ],
            lastUpdated: true,
            editLink: {
                baseUrl: "https://github.com/yukazakiri/koakademy/edit/master/docs/",
            },
            tableOfContents: { minHeadingLevel: 2, maxHeadingLevel: 3 },
            customCss: ["./src/styles/custom.css"],
            social: [{ icon: "github", label: "GitHub", href: "https://github.com/yukazakiri/koakademy" }],
            sidebar,
            expressiveCode: {
                themes: ["github-dark"],
                styleOverrides: {
                    borderRadius: "0.5rem",
                },
            },
        }),
    ],
});
