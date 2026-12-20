@extends('layouts.app')

@section('title', 'Add a document — Admin')

@section('content')
    <div class="lawse-container">
        <div class="section__head">
            <h1 class="lawse-h1">Add a document</h1>
            <p class="lawse-lead">
                Upload a legal document (PDF or plain text). The text is extracted, split into
                provisions, and embedded for retrieval. Files are stored on a private disk and are
                never served publicly.
            </p>
        </div>

        @if (session('errors'))
            <div class="alert alert--error">
                <ul>
                    @foreach (session('errors')->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="post" action="{{ route('admin.documents.store') }}" enctype="multipart/form-data">
            @csrf

            <div class="field">
                <label for="title">Title <span class="req">*</span></label>
                <input type="text" id="title" name="title" value="{{ old('title') }}" required>
            </div>

            <div class="field-grid">
                <div class="field">
                    <label for="document_type">Document type <span class="req">*</span></label>
                    <select id="document_type" name="document_type" required>
                        @foreach ($documentTypes as $type)
                            <option value="{{ $type }}" @selected(old('document_type') === $type)>
                                {{ str_replace('_', ' ', $type) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="jurisdiction">Jurisdiction <span class="req">*</span></label>
                    <select id="jurisdiction" name="jurisdiction" required>
                        @foreach ($jurisdictions as $jurisdiction)
                            <option value="{{ $jurisdiction }}" @selected(old('jurisdiction') === $jurisdiction)>
                                {{ str_replace('_', ' ', $jurisdiction) }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="field">
                <label for="issuing_authority">Issuing authority</label>
                <input type="text" id="issuing_authority" name="issuing_authority" value="{{ old('issuing_authority') }}">
            </div>

            <div class="field-grid">
                <div class="field">
                    <label for="source_url">Source URL</label>
                    <input type="url" id="source_url" name="source_url" value="{{ old('source_url') }}">
                </div>

                <div class="field">
                    <label for="version_date">Version date</label>
                    <input type="date" id="version_date" name="version_date" value="{{ old('version_date') }}">
                </div>
            </div>

            <div class="field">
                <label for="verification_status">Verification status <span class="req">*</span></label>
                <select id="verification_status" name="verification_status" required>
                    @foreach ($verificationStatuses as $status)
                        <option value="{{ $status }}" @selected(old('verification_status', 'unverified') === $status)>
                            {{ ucfirst($status) }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="field">
                <label for="file">Document file (PDF, TXT or MD — up to {{ round($maxUploadKb / 1024) }} MB)</label>
                <input type="file" id="file" name="file" accept=".pdf,.txt,.md">
                <p class="field__hint">
                    Leave empty to register the document by metadata only; provisions will appear
                    once a file is uploaded.
                </p>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn--primary">Save document</button>
                <a href="{{ route('admin.documents.index') }}" class="btn btn--ghost">Cancel</a>
            </div>
        </form>
    </div>
@endsection
