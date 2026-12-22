import { isExternalHttpUrl, sanitizeLegalUrl } from "@/lib/safe-url";
import { cn } from "@/lib/utils";
import ReactMarkdown from "react-markdown";
import remarkBreaks from "remark-breaks";

interface SafeLegalMarkdownProps {
    content: string;
    className?: string;
}

/**
 * Renders operator-authored legal notice markdown without raw HTML parsing
 * (no rehype-raw, no dangerouslySetInnerHTML) and enforces strict URL filtering.
 */
export function SafeLegalMarkdown({ content, className }: SafeLegalMarkdownProps) {
    return (
        <div className={cn("max-w-none space-y-4 text-sm leading-7 sm:text-base", className)}>
            <ReactMarkdown
                remarkPlugins={[remarkBreaks]}
                urlTransform={(url) => sanitizeLegalUrl(url, { allowRelative: true, allowMailto: true }) ?? ""}
                components={{
                    h1: ({ children }) => <h2 className="text-foreground mt-6 text-2xl font-semibold tracking-tight">{children}</h2>,
                    h2: ({ children }) => <h2 className="text-foreground mt-8 text-xl font-semibold tracking-tight sm:text-2xl">{children}</h2>,
                    h3: ({ children }) => <h3 className="text-foreground mt-5 text-lg font-semibold">{children}</h3>,
                    p: ({ children }) => <p className="text-muted-foreground leading-7">{children}</p>,
                    ul: ({ children }) => <ul className="text-muted-foreground list-disc space-y-1 pl-6">{children}</ul>,
                    ol: ({ children }) => <ol className="text-muted-foreground list-decimal space-y-1 pl-6">{children}</ol>,
                    li: ({ children }) => <li className="leading-7">{children}</li>,
                    blockquote: ({ children }) => (
                        <blockquote className="border-amber-500/50 bg-amber-500/10 text-foreground rounded-r-md border-l-4 px-4 py-3 text-sm not-italic">
                            {children}
                        </blockquote>
                    ),
                    strong: ({ children }) => <strong className="text-foreground font-semibold">{children}</strong>,
                    img: ({ alt }) =>
                        alt ? <span className="text-muted-foreground italic">[Image omitted: {alt}]</span> : null,
                    a: ({ href, children }) => {
                        const safeHref = sanitizeLegalUrl(href, { allowRelative: true, allowMailto: true });
                        if (!safeHref) {
                            return <span>{children}</span>;
                        }
                        if (isExternalHttpUrl(safeHref)) {
                            return (
                                <a
                                    href={safeHref}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="text-primary font-medium underline underline-offset-4 hover:opacity-80"
                                >
                                    {children}
                                </a>
                            );
                        }
                        return (
                            <a href={safeHref} className="text-primary font-medium underline underline-offset-4 hover:opacity-80">
                                {children}
                            </a>
                        );
                    },
                }}
            >
                {content}
            </ReactMarkdown>
        </div>
    );
}
