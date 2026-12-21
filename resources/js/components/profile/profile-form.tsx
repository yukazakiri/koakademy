import { formatPersonName } from "@/components/profile/profile-form-utils";
import { AutocompleteFieldInput } from "@/components/ui/autocomplete-field-input";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { InputGroup, InputGroupAddon, InputGroupInput } from "@/components/ui/input-group";
import { Label } from "@/components/ui/label";
import { PhoneInput } from "@/components/ui/phone-input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Separator } from "@/components/ui/separator";
import { Textarea } from "@/components/ui/textarea";
import { PHILIPPINE_CITIES_MUNICIPALITIES, PHILIPPINE_PROVINCES, PHILIPPINE_REGIONS } from "@/data/philippine-geography";
import { Edit3, Link2, Mail, MapPin, Save, UserRound } from "lucide-react";

type PendingEmailChange = {
    new_email: string;
    expires_at: string;
};

type UserProfileData = {
    name: string;
    email: string;
    phone: string;
    address: string;
    city: string;
    state: string;
    country: string;
    postal_code: string;
    website: string;
    bio: string;
    current_password?: string;
    reauth_code?: string;
    totp_code?: string;
};

type FacultyProfileData = {
    first_name: string;
    middle_name: string;
    last_name: string;
    email: string;
    phone_number: string;
    department: string;
    office_hours: string;
    birth_date: string;
    address_line1: string;
    biography: string;
    education: string;
    courses_taught: string;
    gender: string;
    age?: number;
    current_password?: string;
    reauth_code?: string;
    totp_code?: string;
};

const cityOptions = PHILIPPINE_CITIES_MUNICIPALITIES.map((city) => city.name);
const stateOptions = [...PHILIPPINE_PROVINCES.map((province) => province.name), ...PHILIPPINE_REGIONS.map((region) => region.label)];
const countryOptions = [
    "Philippines",
    "Australia",
    "Canada",
    "China",
    "India",
    "Indonesia",
    "Japan",
    "Malaysia",
    "Singapore",
    "South Korea",
    "Thailand",
    "United Kingdom",
    "United States",
    "Vietnam",
];

interface ProfileFormProps {
    userForm: {
        data: UserProfileData;
        setData: <Key extends keyof UserProfileData>(key: Key, value: UserProfileData[Key]) => void;
        errors: Record<string, string>;
        processing: boolean;
    };
    facultyForm?: {
        data: FacultyProfileData;
        setData: <Key extends keyof FacultyProfileData>(key: Key, value: FacultyProfileData[Key]) => void;
        errors: Record<string, string>;
        processing: boolean;
    };
    onSubmit: (event: React.FormEvent) => void;
    onFacultySubmit?: (event: React.FormEvent) => void;
    developerModeEnabled?: boolean;
    defaultCountryCode?: string;
    currentAccountEmail?: string;
    hasPassword?: boolean;
    twoFactorEnabled?: boolean;
    pendingEmailChange?: PendingEmailChange | null;
    sendingReauthCode?: boolean;
    onSendReauthCode?: () => void;
    onCancelPendingEmailChange?: () => void;
}

function normalizeEmailValue(value: string): string {
    return value.trim().toLowerCase();
}

function EmailChangeReauthFields({
    idPrefix,
    hasPassword,
    twoFactorEnabled,
    currentPassword,
    reauthCode,
    totpCode,
    errors,
    sendingReauthCode,
    onChangeCurrentPassword,
    onChangeReauthCode,
    onChangeTotpCode,
    onSendReauthCode,
}: {
    idPrefix: string;
    hasPassword: boolean;
    twoFactorEnabled: boolean;
    currentPassword: string;
    reauthCode: string;
    totpCode: string;
    errors: Record<string, string>;
    sendingReauthCode?: boolean;
    onChangeCurrentPassword: (value: string) => void;
    onChangeReauthCode: (value: string) => void;
    onChangeTotpCode: (value: string) => void;
    onSendReauthCode?: () => void;
}) {
    return (
        <div className="border-primary/25 bg-primary/5 space-y-3 rounded-lg border p-3 md:col-span-2">
            <p className="text-muted-foreground text-xs">
                Changing your account email requires reauthentication. A confirmation link will be sent to the new address, and your current email stays active until verified.
            </p>
            {hasPassword ? (
                <div className="space-y-1.5">
                    <Label htmlFor={`${idPrefix}_current_password`}>Current password *</Label>
                    <Input
                        id={`${idPrefix}_current_password`}
                        type="password"
                        autoComplete="current-password"
                        value={currentPassword}
                        onChange={(event) => onChangeCurrentPassword(event.target.value)}
                        aria-invalid={Boolean(errors.current_password)}
                        required
                    />
                    <FieldError message={errors.current_password} />
                </div>
            ) : (
                <div className="space-y-3">
                    <div className="space-y-1.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <Label htmlFor={`${idPrefix}_reauth_code`}>Verification code sent to current email</Label>
                            {onSendReauthCode && (
                                <Button type="button" variant="outline" size="sm" disabled={sendingReauthCode} onClick={onSendReauthCode}>
                                    {sendingReauthCode ? "Sending..." : "Send code"}
                                </Button>
                            )}
                        </div>
                        <Input
                            id={`${idPrefix}_reauth_code`}
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            placeholder="6-digit code"
                            value={reauthCode}
                            onChange={(event) => onChangeReauthCode(event.target.value)}
                            aria-invalid={Boolean(errors.reauth_code)}
                        />
                        <FieldError message={errors.reauth_code} />
                    </div>
                    {twoFactorEnabled && (
                        <div className="space-y-1.5">
                            <Label htmlFor={`${idPrefix}_totp_code`}>Or authenticator app code</Label>
                            <Input
                                id={`${idPrefix}_totp_code`}
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                placeholder="6-digit authenticator code"
                                value={totpCode}
                                onChange={(event) => onChangeTotpCode(event.target.value)}
                                aria-invalid={Boolean(errors.totp_code)}
                            />
                            <FieldError message={errors.totp_code} />
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

function FieldError({ message }: { message?: string }) {
    return message ? <p className="text-destructive text-sm">{message}</p> : null;
}

export function ProfileForm({
    userForm,
    facultyForm,
    onSubmit,
    onFacultySubmit,
    developerModeEnabled = false,
    defaultCountryCode,
    currentAccountEmail = "",
    hasPassword = true,
    twoFactorEnabled = false,
    pendingEmailChange = null,
    sendingReauthCode = false,
    onSendReauthCode,
    onCancelPendingEmailChange,
}: ProfileFormProps) {
    const user = userForm.data;
    const faculty = facultyForm?.data;
    const baselineEmail = normalizeEmailValue(currentAccountEmail);
    const userEmailChanged = baselineEmail !== "" && normalizeEmailValue(user.email) !== baselineEmail;
    const facultyEmailChanged = Boolean(faculty && baselineEmail !== "" && normalizeEmailValue(faculty.email) !== baselineEmail);

    return (
        <Card id="profile-information" className="border-border/60 bg-card/75 scroll-mt-24 rounded-lg shadow-sm">
            <CardHeader className="pb-4">
                <CardTitle className="flex items-center gap-2">
                    <Edit3 className="h-5 w-5" />
                    Profile Information
                </CardTitle>
                <CardDescription>Keep your account and institutional details current.</CardDescription>
            </CardHeader>
            <CardContent className="space-y-8">
                <form id="profile-form" onSubmit={onSubmit} className="space-y-5">
                    <div>
                        <h3 className="font-semibold">Account details</h3>
                        <p className="text-muted-foreground text-sm">Used for sign-in, communication, and your public profile.</p>
                    </div>

                    {pendingEmailChange && (
                        <div className="border-amber-500/40 bg-amber-500/10 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm">
                            <p className="text-foreground">
                                Email change pending verification to <strong>{pendingEmailChange.new_email}</strong>. Your current address stays active until confirmed.
                            </p>
                            {onCancelPendingEmailChange && (
                                <Button type="button" variant="outline" size="sm" onClick={onCancelPendingEmailChange}>
                                    Cancel request
                                </Button>
                            )}
                        </div>
                    )}

                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2 md:col-span-2">
                            <Label htmlFor="name">Full name *</Label>
                            <InputGroup className="h-9">
                                <InputGroupAddon>
                                    <UserRound />
                                </InputGroupAddon>
                                <InputGroupInput
                                    id="name"
                                    name="name"
                                    autoComplete="name"
                                    value={user.name}
                                    onChange={(event) => userForm.setData("name", event.target.value)}
                                    onBlur={(event) => userForm.setData("name", formatPersonName(event.target.value))}
                                    aria-invalid={Boolean(userForm.errors.name)}
                                    required
                                />
                            </InputGroup>
                            <FieldError message={userForm.errors.name} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="email">Email address *</Label>
                            <InputGroup className="h-9">
                                <InputGroupAddon>
                                    <Mail />
                                </InputGroupAddon>
                                <InputGroupInput
                                    id="email"
                                    name="email"
                                    type="email"
                                    inputMode="email"
                                    autoComplete="email"
                                    value={user.email}
                                    onChange={(event) => userForm.setData("email", event.target.value)}
                                    aria-invalid={Boolean(userForm.errors.email)}
                                    required
                                />
                            </InputGroup>
                            <FieldError message={userForm.errors.email} />
                        </div>

                        {userEmailChanged && (
                            <EmailChangeReauthFields
                                idPrefix="user_email"
                                hasPassword={hasPassword}
                                twoFactorEnabled={twoFactorEnabled}
                                currentPassword={user.current_password || ""}
                                reauthCode={user.reauth_code || ""}
                                totpCode={user.totp_code || ""}
                                errors={userForm.errors}
                                sendingReauthCode={sendingReauthCode}
                                onChangeCurrentPassword={(value) => userForm.setData("current_password", value)}
                                onChangeReauthCode={(value) => userForm.setData("reauth_code", value)}
                                onChangeTotpCode={(value) => userForm.setData("totp_code", value)}
                                onSendReauthCode={onSendReauthCode}
                            />
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="phone">Phone number</Label>
                            <PhoneInput
                                id="phone"
                                value={user.phone}
                                onChange={(value) => userForm.setData("phone", value)}
                                defaultCountryCode={defaultCountryCode}
                            />
                            <FieldError message={userForm.errors.phone} />
                        </div>

                        <div className="space-y-2 md:col-span-2">
                            <Label htmlFor="address">Street address</Label>
                            <InputGroup className="h-9">
                                <InputGroupAddon>
                                    <MapPin />
                                </InputGroupAddon>
                                <InputGroupInput
                                    id="address"
                                    name="street-address"
                                    autoComplete="street-address"
                                    value={user.address}
                                    onChange={(event) => userForm.setData("address", event.target.value)}
                                    aria-invalid={Boolean(userForm.errors.address)}
                                    placeholder="House number, street, and barangay"
                                />
                            </InputGroup>
                            <FieldError message={userForm.errors.address} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="city">City or municipality</Label>
                            <AutocompleteFieldInput
                                id="city"
                                value={user.city}
                                onChange={(value) => userForm.setData("city", value)}
                                fieldName="city"
                                options={cityOptions}
                                placeholder="Search or enter city"
                                aria-invalid={Boolean(userForm.errors.city)}
                            />
                            <FieldError message={userForm.errors.city} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="state">Province or region</Label>
                            <AutocompleteFieldInput
                                id="state"
                                value={user.state}
                                onChange={(value) => userForm.setData("state", value)}
                                fieldName="state"
                                options={stateOptions}
                                placeholder="Search or enter province or region"
                                aria-invalid={Boolean(userForm.errors.state)}
                            />
                            <FieldError message={userForm.errors.state} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="country">Country</Label>
                            <AutocompleteFieldInput
                                id="country"
                                value={user.country}
                                onChange={(value) => userForm.setData("country", value)}
                                fieldName="country"
                                options={countryOptions}
                                placeholder="Search or enter country"
                                aria-invalid={Boolean(userForm.errors.country)}
                            />
                            <FieldError message={userForm.errors.country} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="postal_code">Postal code</Label>
                            <Input
                                id="postal_code"
                                name="postal-code"
                                inputMode="numeric"
                                autoComplete="postal-code"
                                value={user.postal_code}
                                onChange={(event) => userForm.setData("postal_code", event.target.value)}
                                aria-invalid={Boolean(userForm.errors.postal_code)}
                            />
                            <FieldError message={userForm.errors.postal_code} />
                        </div>

                        {developerModeEnabled && (
                            <div className="space-y-2 md:col-span-2">
                                <Label htmlFor="website">Portfolio link</Label>
                                <InputGroup className="h-9">
                                    <InputGroupAddon>
                                        <Link2 />
                                    </InputGroupAddon>
                                    <InputGroupInput
                                        id="website"
                                        name="url"
                                        type="url"
                                        inputMode="url"
                                        autoComplete="url"
                                        value={user.website}
                                        onChange={(event) => userForm.setData("website", event.target.value)}
                                        aria-invalid={Boolean(userForm.errors.website)}
                                        placeholder="https://example.com"
                                    />
                                </InputGroup>
                                <FieldError message={userForm.errors.website} />
                            </div>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="bio">Bio</Label>
                        <Textarea
                            id="bio"
                            value={user.bio}
                            onChange={(event) => userForm.setData("bio", event.target.value)}
                            aria-invalid={Boolean(userForm.errors.bio)}
                            placeholder="Share a short professional overview"
                            rows={4}
                        />
                        <FieldError message={userForm.errors.bio} />
                    </div>

                    <div className="flex justify-end">
                        <Button type="submit" disabled={userForm.processing} className="rounded-lg">
                            <Save className="mr-2 h-4 w-4" />
                            {userForm.processing ? "Saving..." : "Save account details"}
                        </Button>
                    </div>
                </form>

                {facultyForm && faculty && onFacultySubmit && (
                    <>
                        <Separator />
                        <form id="faculty-form" onSubmit={onFacultySubmit} className="space-y-5">
                            <div>
                                <h3 className="font-semibold">Faculty record</h3>
                                <p className="text-muted-foreground text-sm">Academic and office information used across faculty services.</p>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                                {(
                                    [
                                        ["first_name", "First name *", "given-name"],
                                        ["middle_name", "Middle name", "additional-name"],
                                        ["last_name", "Last name *", "family-name"],
                                    ] as const
                                ).map(([key, label, autoComplete]) => (
                                    <div key={key} className="space-y-2">
                                        <Label htmlFor={`faculty_${key}`}>{label}</Label>
                                        <Input
                                            id={`faculty_${key}`}
                                            autoComplete={autoComplete}
                                            value={faculty[key]}
                                            onChange={(event) => facultyForm.setData(key, event.target.value)}
                                            onBlur={(event) => facultyForm.setData(key, formatPersonName(event.target.value))}
                                            aria-invalid={Boolean(facultyForm.errors[key])}
                                            required={key !== "middle_name"}
                                        />
                                        <FieldError message={facultyForm.errors[key]} />
                                    </div>
                                ))}

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_email">Faculty email *</Label>
                                    <InputGroup className="h-9">
                                        <InputGroupAddon>
                                            <Mail />
                                        </InputGroupAddon>
                                        <InputGroupInput
                                            id="faculty_email"
                                            type="email"
                                            autoComplete="email"
                                            value={faculty.email}
                                            onChange={(event) => facultyForm.setData("email", event.target.value)}
                                            aria-invalid={Boolean(facultyForm.errors.email)}
                                            required
                                        />
                                    </InputGroup>
                                    <FieldError message={facultyForm.errors.email} />
                                </div>

                                {facultyEmailChanged && (
                                    <div className="lg:col-span-3">
                                        <EmailChangeReauthFields
                                            idPrefix="faculty_email"
                                            hasPassword={hasPassword}
                                            twoFactorEnabled={twoFactorEnabled}
                                            currentPassword={faculty.current_password || ""}
                                            reauthCode={faculty.reauth_code || ""}
                                            totpCode={faculty.totp_code || ""}
                                            errors={facultyForm.errors}
                                            sendingReauthCode={sendingReauthCode}
                                            onChangeCurrentPassword={(value) => facultyForm.setData("current_password", value)}
                                            onChangeReauthCode={(value) => facultyForm.setData("reauth_code", value)}
                                            onChangeTotpCode={(value) => facultyForm.setData("totp_code", value)}
                                            onSendReauthCode={onSendReauthCode}
                                        />
                                    </div>
                                )}

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_phone">Phone number</Label>
                                    <PhoneInput
                                        id="faculty_phone"
                                        value={faculty.phone_number}
                                        onChange={(value) => facultyForm.setData("phone_number", value)}
                                        defaultCountryCode={defaultCountryCode}
                                    />
                                    <FieldError message={facultyForm.errors.phone_number} />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_department">Department</Label>
                                    <Input
                                        id="faculty_department"
                                        value={faculty.department}
                                        onChange={(event) => facultyForm.setData("department", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.department)}
                                    />
                                    <FieldError message={facultyForm.errors.department} />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_office_hours">Office hours</Label>
                                    <Input
                                        id="faculty_office_hours"
                                        value={faculty.office_hours}
                                        onChange={(event) => facultyForm.setData("office_hours", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.office_hours)}
                                        placeholder="Mon-Fri, 9:00 AM-5:00 PM"
                                    />
                                    <FieldError message={facultyForm.errors.office_hours} />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_birth_date">Birth date</Label>
                                    <Input
                                        id="faculty_birth_date"
                                        type="date"
                                        autoComplete="bday"
                                        value={faculty.birth_date}
                                        onChange={(event) => facultyForm.setData("birth_date", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.birth_date)}
                                    />
                                    <FieldError message={facultyForm.errors.birth_date} />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_age">Age</Label>
                                    <Input
                                        id="faculty_age"
                                        type="number"
                                        min={18}
                                        max={100}
                                        value={faculty.age ?? ""}
                                        onChange={(event) =>
                                            facultyForm.setData("age", event.target.value === "" ? undefined : Number(event.target.value))
                                        }
                                        aria-invalid={Boolean(facultyForm.errors.age)}
                                    />
                                    <FieldError message={facultyForm.errors.age} />
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="faculty_gender">Gender</Label>
                                    <Select value={faculty.gender} onValueChange={(value) => facultyForm.setData("gender", value)}>
                                        <SelectTrigger id="faculty_gender" aria-invalid={Boolean(facultyForm.errors.gender)}>
                                            <SelectValue placeholder="Select gender" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="male">Male</SelectItem>
                                            <SelectItem value="female">Female</SelectItem>
                                            <SelectItem value="other">Other</SelectItem>
                                            <SelectItem value="prefer_not_to_say">Prefer not to say</SelectItem>
                                        </SelectContent>
                                    </Select>
                                    <FieldError message={facultyForm.errors.gender} />
                                </div>

                                <div className="space-y-2 lg:col-span-3">
                                    <Label htmlFor="faculty_address">Address</Label>
                                    <InputGroup className="h-9">
                                        <InputGroupAddon>
                                            <MapPin />
                                        </InputGroupAddon>
                                        <InputGroupInput
                                            id="faculty_address"
                                            autoComplete="street-address"
                                            value={faculty.address_line1}
                                            onChange={(event) => facultyForm.setData("address_line1", event.target.value)}
                                            aria-invalid={Boolean(facultyForm.errors.address_line1)}
                                        />
                                    </InputGroup>
                                    <FieldError message={facultyForm.errors.address_line1} />
                                </div>
                            </div>

                            <div className="grid gap-4 lg:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="faculty_education">Education</Label>
                                    <Textarea
                                        id="faculty_education"
                                        value={faculty.education}
                                        onChange={(event) => facultyForm.setData("education", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.education)}
                                        rows={4}
                                        placeholder="One qualification per line"
                                    />
                                    <FieldError message={facultyForm.errors.education} />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="faculty_courses">Courses taught</Label>
                                    <Textarea
                                        id="faculty_courses"
                                        value={faculty.courses_taught}
                                        onChange={(event) => facultyForm.setData("courses_taught", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.courses_taught)}
                                        rows={4}
                                        placeholder="Separate courses with commas"
                                    />
                                    <FieldError message={facultyForm.errors.courses_taught} />
                                </div>
                                <div className="space-y-2 lg:col-span-2">
                                    <Label htmlFor="faculty_biography">Faculty biography</Label>
                                    <Textarea
                                        id="faculty_biography"
                                        value={faculty.biography}
                                        onChange={(event) => facultyForm.setData("biography", event.target.value)}
                                        aria-invalid={Boolean(facultyForm.errors.biography)}
                                        rows={5}
                                    />
                                    <FieldError message={facultyForm.errors.biography} />
                                </div>
                            </div>

                            <div className="flex justify-end">
                                <Button type="submit" disabled={facultyForm.processing} className="rounded-lg">
                                    <Save className="mr-2 h-4 w-4" />
                                    {facultyForm.processing ? "Saving..." : "Save faculty record"}
                                </Button>
                            </div>
                        </form>
                    </>
                )}
            </CardContent>
        </Card>
    );
}
