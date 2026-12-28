import { triggerGlobalCommandPalette } from "@/components/global-command-palette";
import { SemesterSelector, SemesterSelectorProps } from "@/components/semester-selector";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { AnimatedThemeToggler } from "@/components/ui/animated-theme-toggler";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Separator } from "@/components/ui/separator";
import { SidebarTrigger } from "@/components/ui/sidebar";
import { useIsMobile } from "@/hooks/use-mobile";
import { normalizePortalRole } from "@/lib/portal-role";
import { User } from "@/types/user";
import { Link, router, usePage } from "@inertiajs/react";
import { IconSearch } from "@tabler/icons-react";
import { Bell, ChevronDown, LogOut, Sparkles, UserRound } from "lucide-react";
import { useEffect, useState } from "react";
import { AiChatSheet } from "@/components/ai";

interface SiteHeaderProps {
    user?: User;
}

export function SiteHeader({ user }: SiteHeaderProps) {
    const { props, url } = usePage<{ settings?: SemesterSelectorProps; notifications?: { unread_count?: number } }>();
    const { settings, notifications } = props;
    const unreadNotifications = notifications?.unread_count ?? 0;
    const [shortcutHint, setShortcutHint] = useState("Ctrl K");
    const [showLogoutDialog, setShowLogoutDialog] = useState(false);
    const isMobile = useIsMobile();

    useEffect(() => {
        if (typeof window === "undefined") {
            return;
        }

        const isMac = window.navigator.userAgent.toLowerCase().includes("mac");
        setShortcutHint(isMac ? "⌘ K" : "Ctrl K");
    }, []);

    const role = normalizePortalRole(user?.role);
    const isFaculty = ["professor", "associate_professor", "assistant_professor", "instructor", "part_time_faculty"].includes(role);
    const isStudent = ["student", "graduate_student", "shs_student"].includes(role);

    const profileLink = isFaculty ? "/faculty/profile" : isStudent ? "/student/profile" : "/profile";
    const headerTitle = (() => {
        const path = url.split("?")[0];

        if (path.includes("/classes/") && isStudent) return "Class Detail";
        if (path.includes("/classes/")) return "Class Workspace";
        if (path.includes("/classes")) return isStudent ? "My Academics" : "My Classes";
        if (path.includes("/tuition")) return "Tuition & Fees";
        if (path.includes("/schedule")) return "Class Schedule";
        if (path.includes("/documents")) return "Documents";
        if (path.includes("/services")) return "Services & Events";
        if (path.includes("/announcements")) return "Announcements";
        if (path.includes("/resources")) return "Online Resources";
        if (path.includes("/action-center")) return "Action Center";
        if (path.includes("/attendance")) return "Attendance";
        if (path.includes("/grades")) return "Grades";
        if (path.includes("/forms")) return "Forms";
        if (path.includes("/notifications")) return "Notifications";
        if (path.includes("/profile")) return "Account & Profile";
        if (path.includes("/help")) return "Help & Support";
        if (path.includes("/id-card")) return "Digital ID";

        return "Dashboard";
    })();

    const searchPlaceholder = isStudent
        ? "Search classes, schedule, or tuition…"
        : isFaculty
          ? "Search classes, students, or tasks…"
          : "Search classes and students…";

    const defaultAgent = isStudent
        ? "student_advisor"
        : isFaculty
          ? "faculty_copilot"
          : "campus_support";

    return (
        <header className="border-border/60 bg-background/80 sticky top-0 z-30 flex h-(--header-height) shrink-0 items-center gap-2 border-b backdrop-blur-xl transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-(--header-height)">
            <div className="flex w-full items-center gap-1 px-3 py-2 lg:gap-2 lg:px-6">
                <SidebarTrigger className="-ml-1" />
                <Separator orientation="vertical" className="mx-2 data-[orientation=vertical]:h-4" />
                <h1 className="text-foreground min-w-0 truncate text-sm font-semibold sm:text-base md:shrink-0">{headerTitle}</h1>

                <button
                    type="button"
                    onClick={() => triggerGlobalCommandPalette()}
                    className="border-border/60 bg-card/70 text-muted-foreground hover:bg-accent hover:text-accent-foreground ml-2 hidden h-9 w-full items-center gap-2 rounded-lg border px-3 text-left text-sm shadow-sm transition-colors active:scale-[0.99] md:flex md:max-w-[200px] xl:max-w-[220px] 2xl:max-w-sm"
                >
                    <IconSearch className="h-4 w-4 shrink-0" />
                    <span className="flex-1 truncate">{searchPlaceholder}</span>
                    <span className="text-muted-foreground shrink-0 font-mono text-xs">{shortcutHint}</span>
                </button>

                <div className="ml-auto flex min-w-0 items-center gap-1.5 sm:gap-2">
                    <button
                        type="button"
                        onClick={() => triggerGlobalCommandPalette()}
                        aria-label="Open search"
                        className="border-border/60 bg-card/70 text-muted-foreground hover:bg-accent hover:text-accent-foreground inline-flex h-9 w-9 items-center justify-center rounded-lg border shadow-xs transition-colors active:scale-95 md:hidden"
                    >
                        <IconSearch className="h-4 w-4" />
                    </button>
                    {isMobile && (
                        <Link
                            href="/notifications"
                            aria-label="Notifications"
                            className="border-border/60 bg-card/70 text-muted-foreground hover:bg-accent hover:text-accent-foreground relative inline-flex h-9 w-9 items-center justify-center rounded-lg border shadow-xs transition-colors active:scale-95"
                        >
                            <Bell className="size-4" />
                            {unreadNotifications > 0 && (
                                <span className="bg-destructive text-destructive-foreground absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full px-1 font-mono text-[10px] font-semibold">
                                    {unreadNotifications > 9 ? "9+" : unreadNotifications}
                                </span>
                            )}
                        </Link>
                    )}
                    {settings && (
                        <div className="hidden xl:block">
                            <SemesterSelector {...settings} />
                        </div>
                    )}
                    <AiChatSheet
                        defaultAgent={defaultAgent}
                        trigger={
                            <button
                                type="button"
                                className="border-border/60 bg-card/70 hover:bg-accent hover:text-accent-foreground text-foreground inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-medium shadow-xs transition-colors"
                                title="Open AI Assistant"
                            >
                                <Sparkles className="size-3.5 text-indigo-500" />
                                <span className="hidden sm:inline">AI Copilot</span>
                            </button>
                        }
                    />
                    <AnimatedThemeToggler className="text-primary hover:bg-accent hover:text-accent-foreground focus-visible:ring-ring inline-flex h-9 w-9 shrink-0 items-center justify-center gap-2 rounded-md px-0 text-sm font-medium whitespace-nowrap transition-all duration-200 focus-visible:ring-1 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0" />

                    {/* Desktop Text Info */}
                    {user && (
                        <div className="text-muted-foreground hidden max-w-[320px] min-w-0 items-center gap-1.5 text-sm 2xl:flex">
                            <span className="text-foreground truncate">{user.name}</span>
                            <span className="text-foreground shrink-0 text-xs">•</span>
                            <span className="text-foreground shrink-0 whitespace-nowrap text-xs">{user.role}</span>
                        </div>
                    )}

                    {/* Mobile User Menu */}
                    {isMobile && user && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <button className="hover:bg-accent focus-visible:ring-primary flex items-center gap-1.5 rounded-full p-0.5 transition-all focus:outline-none focus-visible:ring-2 active:scale-95">
                                    <Avatar className="ring-primary/20 size-8 ring-2">
                                        <AvatarImage src={user.avatar ?? undefined} alt={user.name} />
                                        <AvatarFallback className="bg-primary/10 text-primary text-xs font-semibold">
                                            {user.name.slice(0, 2).toUpperCase()}
                                        </AvatarFallback>
                                    </Avatar>
                                    <ChevronDown className="text-muted-foreground size-3.5" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent className="w-64 rounded-xl p-2" align="end" sideOffset={8}>
                                {/* User info header */}
                                <div className="bg-accent/50 mb-2 flex items-center gap-3 rounded-lg p-3">
                                    <Avatar className="ring-primary/20 size-11 ring-2">
                                        <AvatarImage src={user.avatar ?? undefined} alt={user.name} />
                                        <AvatarFallback className="bg-primary/10 text-primary font-semibold">
                                            {user.name.slice(0, 2).toUpperCase()}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="flex flex-col overflow-hidden">
                                        <span className="text-foreground truncate text-sm font-semibold">{user.name}</span>
                                        <span className="text-muted-foreground truncate text-xs">{user.email}</span>
                                        <span className="bg-primary/10 text-primary mt-0.5 inline-flex w-fit items-center rounded-full px-2 py-0.5 text-[10px] font-medium">
                                            {user.role}
                                        </span>
                                    </div>
                                </div>

                                <DropdownMenuSeparator />

                                <DropdownMenuLabel className="text-muted-foreground px-2 text-xs">Quick Actions</DropdownMenuLabel>

                                <DropdownMenuItem asChild className="cursor-pointer rounded-lg">
                                    <Link href={profileLink} className="flex items-center gap-3 px-2 py-2.5">
                                        <span className="bg-muted flex size-8 items-center justify-center rounded-lg">
                                            <UserRound className="size-4" />
                                        </span>
                                        <span className="font-medium">Profile</span>
                                    </Link>
                                </DropdownMenuItem>

                                <DropdownMenuSeparator />

                                <DropdownMenuItem
                                    className="cursor-pointer rounded-lg text-red-600 focus:bg-red-50 focus:text-red-600 dark:focus:bg-red-950/50"
                                    onClick={() => setShowLogoutDialog(true)}
                                >
                                    <div className="flex items-center gap-3 px-2 py-2.5">
                                        <span className="flex size-8 items-center justify-center rounded-lg bg-red-100 dark:bg-red-950/50">
                                            <LogOut className="size-4" />
                                        </span>
                                        <span className="font-medium">Log out</span>
                                    </div>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            </div>

            <AlertDialog open={showLogoutDialog} onOpenChange={setShowLogoutDialog}>
                <AlertDialogContent className="sm:max-w-md">
                    <AlertDialogHeader>
                        <AlertDialogTitle>Log out of your account?</AlertDialogTitle>
                        <AlertDialogDescription>You will be redirected to the login page.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction className="bg-red-600 text-white hover:bg-red-700" onClick={() => router.post("/logout")}>
                            Log out
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </header>
    );
}
