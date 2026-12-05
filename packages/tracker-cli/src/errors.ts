export class TrackerError extends Error {
    readonly exitCode: number = 1;

    constructor(message: string) {
        super(message);
        this.name = new.target.name;
    }
}

export class UsageError extends TrackerError {
    override readonly exitCode = 2;
}

export class ConfigError extends TrackerError {}

export class ApiError extends TrackerError {
    constructor(
        message: string,
        readonly status: number,
    ) {
        super(message);
    }
}
