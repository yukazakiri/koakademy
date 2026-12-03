import FloatingSocialMedia from "@/components/Shared/FloatingSocialMedia";
import Navbar from "@/components/Shared/Navbar";
import { cn } from "@/lib/utils";
import { LayoutProps } from "@/types/Types";
import ThemeWrapper from "@/wrappers/ThemeWrapper";
import { Head } from "@inertiajs/react";
import { FC } from "react";
import { Toaster } from "sonner";

const FrontWrapper: FC<LayoutProps> = (props) => {
    const { children, title } = props;

    return (
        <ThemeWrapper>
            <Head title={title} />
            <Toaster position="bottom-center" theme="dark" />
            <Navbar />
            <div
                className={cn(
                    "w-screen",
                    "[background-size:60px_60px]",
                    "[background-image:linear-gradient(to_right,#f1f1f1_1px,transparent_1px),linear-gradient(to_bottom,#f1f1f1_1px,transparent_1px)]",
                    "dark:[background-image:linear-gradient(to_right,#181818_1px,transparent_1px),linear-gradient(to_bottom,#181818_1px,transparent_1px)]",
                )}
            >
                <div className="mx-auto max-w-7xl">{children}</div>
            </div>
            <FloatingSocialMedia />
        </ThemeWrapper>
    );
};

export default FrontWrapper;
