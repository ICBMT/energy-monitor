import AppLogoIcon from './app-logo-icon';

export default function AppLogo() {
    return (
        <>
            <div className="from-primary to-primary/75 text-primary-foreground flex aspect-square size-8 items-center justify-center rounded-lg bg-gradient-to-br shadow-sm">
                <AppLogoIcon className="size-5 fill-current" />
            </div>
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate leading-none font-semibold">EnergyMonitor</span>
                <span className="text-muted-foreground truncate text-xs">IoT dashboard</span>
            </div>
        </>
    );
}
