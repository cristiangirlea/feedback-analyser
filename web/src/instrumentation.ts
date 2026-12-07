// Runs once when the server starts; the check itself is Node-only, so it is loaded only there.
export async function register(): Promise<void> {
  if (process.env.NEXT_RUNTIME === 'nodejs') {
    const { requireSettings } = await import('./instrumentation-node');
    requireSettings();
  }
}
