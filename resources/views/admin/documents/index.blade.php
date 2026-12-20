@extends('layouts.app')

@section('title', 'Documents — Admin')

@section('content')
    <div class="lawse-container">
        <div class="admin-header">
            <h1 class="lawse-h1">Documents</h1>
            <a href="{{ route('admin.documents.create') }}" class="btn btn--primary">Add a document</a>
        </div>

        @if (session('success'))
            <div class="alert alert--success">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert--error">{{ session('error') }}</div>
        @endif

        @if ($documents->count() === 0)
            <div class="alert">No documents have been uploaded yet.
                <a href="{{ route('admin.documents.create') }}">Upload the first one</a>.</div>
        @endif

        @if ($documents->count() > 0)
            <div class="table-wrap">
                <table class="lawse-table">
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Type</th>
                            <th>Jurisdiction</th>
                            <th>Status</th>
                            <th>Provisions</th>
                            <th>Added</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($documents as $document)
                            <tr>
                                <td>
                                    <a href="{{ route('sources.show', $document) }}">{{ $document->title }}</a>
                                </td>
                                <td>{{ str_replace('_', ' ', $document->document_type) }}</td>
                                <td>{{ str_replace('_', ' ', $document->jurisdiction) }}</td>
                                <td><span class="badge badge--{{ $document->verification_status }}">{{ $document->verification_status }}</span></td>
                                <td>{{ $document->chunks_count }}</td>
                                <td>{{ $document->created_at->format('d M Y') }}</td>
                                <td>
                                    <form method="post" action="{{ route('admin.documents.destroy', $document) }}"
                                          onsubmit="return confirm('Delete {{ $document->title }} and all of its provisions?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn--danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $documents->links() }}
        @endif
    </div>
@endsection
