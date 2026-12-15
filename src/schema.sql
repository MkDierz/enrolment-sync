CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    course_code TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL CHECK (ends_at >= starts_at),
    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    UNIQUE (email, course_code, role)
);
