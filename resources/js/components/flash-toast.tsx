import { cn } from '@/lib/utils';
import { usePage } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, X } from 'lucide-react';
import { useEffect, useState } from 'react';

type Flash = {
    success?: string | null;
    error?: string | null;
};

type ToastMessage = {
    type: 'success' | 'error';
    text: string;
};

/**
 * Shows the session flash (success / error) as a toast in the bottom-right corner
 * so feedback never shifts the page layout. Auto-dismisses after a few seconds.
 */
export function FlashToast({ className }: { className?: string }) {
    const { flash } = usePage().props as { flash?: Flash };
    const [toast, setToast] = useState<ToastMessage | null>(null);
    const [visible, setVisible] = useState(false);

    useEffect(() => {
        const next: ToastMessage | null = flash?.success
            ? { type: 'success', text: flash.success }
            : flash?.error
              ? { type: 'error', text: flash.error }
              : null;

        if (!next) {
            return;
        }

        setToast(next);
        setVisible(true);

        const timer = window.setTimeout(() => setVisible(false), 5000);

        return () => window.clearTimeout(timer);
    }, [flash]);

    if (!toast || !visible) {
        return null;
    }

    const isSuccess = toast.type === 'success';

    return (
        <div
            role="status"
            aria-live="polite"
            className={cn(
                'fixed right-4 bottom-4 z-50 flex max-w-sm items-start gap-3 rounded-xl border px-4 py-3 text-sm shadow-lg',
                'animate-in fade-in-0 slide-in-from-bottom-2 duration-200',
                isSuccess ? 'bg-card text-card-foreground border-emerald-500/30' : 'border-destructive/40 bg-card text-card-foreground',
                className,
            )}
        >
            {isSuccess ? (
                <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-500" />
            ) : (
                <AlertCircle className="text-destructive mt-0.5 size-4 shrink-0" />
            )}
            <p className="min-w-0 flex-1 leading-snug">{toast.text}</p>
            <button
                type="button"
                onClick={() => setVisible(false)}
                className="text-muted-foreground hover:bg-muted hover:text-foreground rounded-md p-0.5 transition-colors"
                aria-label="Dismiss notification"
            >
                <X className="size-3.5" />
            </button>
        </div>
    );
}
