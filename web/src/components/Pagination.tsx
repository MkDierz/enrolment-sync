interface PaginationProps {
  page: number;
  perPage: number;
  totalMatching: number;
  onPageChange: (page: number) => void;
}

const buttonClass =
  "rounded border border-gray-400 px-3 py-1 font-medium disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800";

/** Previous/Next server-side paging controls. */
export default function Pagination({
  page,
  perPage,
  totalMatching,
  onPageChange,
}: PaginationProps) {
  const totalPages = Math.max(1, Math.ceil(totalMatching / perPage));

  return (
    <div className="flex items-center gap-3">
      <button
        type="button"
        aria-label="Previous page"
        disabled={page <= 1}
        onClick={() => onPageChange(page - 1)}
        className={buttonClass}
      >
        Previous
      </button>
      <span>
        Page {page} of {totalPages}
      </span>
      <button
        type="button"
        aria-label="Next page"
        disabled={page >= totalPages}
        onClick={() => onPageChange(page + 1)}
        className={buttonClass}
      >
        Next
      </button>
    </div>
  );
}
