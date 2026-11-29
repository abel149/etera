@extends('layouts.admin')

@section('content')
<div class="page-wrapper">
<div class="page-content">
<h2 class="mb-4">Transactions & Activities</h2>

{{-- Server-side filter form --}}
<div class="card mb-4 shadow-sm">
<div class="card-body">
<form method="GET" action="{{ route('admin.transactions.index') }}" id="filterForm">
<div class="row g-3 align-items-end">

    <div class="col-md-2">
        <label class="form-label">From</label>
        <input type="date" name="from" id="fromDate" class="form-control"
               value="{{ $filters['from'] }}">
    </div>

    <div class="col-md-2">
        <label class="form-label">To</label>
        <input type="date" name="to" id="toDate" class="form-control"
               value="{{ $filters['to'] }}">
    </div>

    <div class="col-md-4">
        <label class="form-label">Search by name or phone</label>
        <input type="text" name="search" id="searchInput" class="form-control"
               placeholder="Name or phone number…"
               value="{{ $filters['search'] }}">
    </div>

    <div class="col-md-4 d-flex gap-2 align-items-end flex-wrap">
        <button type="submit" class="btn btn-primary">Search</button>
        <a href="{{ route('admin.transactions.index') }}" class="btn btn-outline-secondary">Clear</a>

        <div class="btn-group ms-auto">
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="setPreset('today')">Today</button>
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="setPreset('month')">This Month</button>
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="setPreset('year')">This Year</button>
        </div>
    </div>

</div>
</form>
</div>
</div>

@if($filters['from'] || $filters['to'] || $filters['search'])
<div class="alert alert-info py-2 mb-3">
    Showing filtered results
    @if($filters['from']) from <strong>{{ $filters['from'] }}</strong>@endif
    @if($filters['to']) to <strong>{{ $filters['to'] }}</strong>@endif
    @if($filters['search']) matching <strong>"{{ $filters['search'] }}"</strong>@endif
    — <strong>{{ $totalCount }}</strong> record(s) found.
</div>
@endif

{{-- Summary (server-side) --}}
<div class="row mb-4">
<div class="col-md-3 mb-2"><div class="card bg-secondary text-white text-center"><div class="card-body"><h6>Total Revenue</h6><h4>{{ number_format($summary['revenue'], 2) }} ETB</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-success text-white text-center"><div class="card-body"><h6>Paid Incoming</h6><h4>{{ number_format($summary['paid_invoices'], 2) }} ETB</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-warning text-white text-center"><div class="card-body"><h6>Pending Incoming</h6><h4>{{ number_format($summary['pending_invoices'], 2) }} ETB</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-warning text-white text-center"><div class="card-body"><h6>Pending Payouts</h6><h4>{{ number_format($summary['pending_com'], 2) }} ETB</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-success text-white text-center"><div class="card-body"><h6>Paid Payouts</h6><h4>{{ number_format($summary['paid_com'], 2) }} ETB</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-info text-white text-center"><div class="card-body"><h6>Total Files Returned</h6><h4>{{ $summary['files'] }}</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-primary text-white text-center"><div class="card-body"><h6>Total PIs Returned|Others</h6><h4>{{ $summary['apps'] }}</h4></div></div></div>
<div class="col-md-3 mb-2"><div class="card bg-primary text-white text-center"><div class="card-body"><h6>Net Revenue</h6><h4>{{ number_format($summary['net'], 2) }} ETB</h4></div></div></div>
</div>

{{-- Transactions --}}
<div class="row" id="transactionCards"></div>

<div class="text-center my-3">
<button class="btn btn-outline-primary btn-sm me-2" id="showLessBtn" style="display:none;" onclick="showLess()">Show Less</button>
<button class="btn btn-outline-primary btn-sm" id="showMoreBtn" style="display:none;" onclick="showMore()">Show More</button>
<div id="txLoading" class="spinner-border spinner-border-sm text-primary" role="status" style="display:none;">
<span class="visually-hidden">Loading...</span>
</div>
</div>

</div>
</div>

{{-- Modal --}}
<div class="modal fade" id="txModal" tabindex="-1">
<div class="modal-dialog modal-lg modal-dialog-centered">
<div class="modal-content" id="printArea">
<div class="modal-header">
<h5 class="modal-title">Transaction Receipt</h5>
<button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>

<div class="modal-body">
<div class="d-flex justify-content-between mb-3">
<div>
<strong id="cName">Etera</strong><br>
TIN: <span id="cTin">123456789</span><br>
Phone: <span id="cPhone">+251 911 000 000</span><br>
Address: <span id="cAddress">Addis Ababa, Ethiopia</span>
</div>
<div class="text-end">
<strong>Paid To:</strong><br>
<span id="uName"></span><br>
Phone: <span id="uPhone"></span>
</div>
</div>

<hr>

<table class="table">
<tr><th>File Number</th><td id="fileNum">N/A</td></tr>
<tr><th>License Plate</th><td id="plateNo">N/A</td></tr>
<tr><th>Invoice SKU</th><td id="skuVal">N/A</td></tr>
<tr><th>Net Amount</th><td id="netVal"></td></tr>
<tr><th>VAT (15%)</th><td id="vatVal"></td></tr>
<tr class="fw-bold"><th>Gross Total</th><td id="grossVal"></td></tr>
</table>
</div>

<div class="modal-footer">
<button class="btn btn-primary" onclick="printReceipt()">Print</button>
<button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
</div>
</div>
</div>

<script>
const txUrl = window.location.pathname + '/data';
const filterParams = new URLSearchParams(window.location.search);
let currentPage = 0;
let hasMore = true;
let loading = false;

function toDateInputValue(d){
    return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');
}

function setPreset(type){
    const now = new Date();
    let from = null;
    const to = toDateInputValue(now);

    if(type==='today')      from = toDateInputValue(now);
    else if(type==='month') from = toDateInputValue(new Date(now.getFullYear(), now.getMonth(), 1));
    else if(type==='year')  from = toDateInputValue(new Date(now.getFullYear(), 0, 1));

    if(from !== null){
        fromDate.value = from;
        toDate.value   = to;
    }

    document.getElementById('filterForm').submit();
}

function fetchPage(page, append) {
if (loading) return;
loading = true;
document.getElementById('txLoading').style.display = '';

const params = new URLSearchParams(filterParams);
params.set('page', page);

fetch(txUrl + '?' + params.toString())
.then(r => r.json())
.then(res => {
currentPage = res.page;
hasMore = res.has_more;

if (!append) document.getElementById('transactionCards').innerHTML = '';
renderCards(res.data);
updateButtons();
})
.catch(() => {
document.getElementById('transactionCards').innerHTML += '<div class="col-12 text-center text-danger">Failed to load transactions. Please refresh.</div>';
})
.finally(() => {
loading = false;
document.getElementById('txLoading').style.display = 'none';
});
}

function renderCards(data) {
const container = document.getElementById('transactionCards');
data.forEach(t => {
container.innerHTML += `
<div class="col-12 mb-2">
<div class="card shadow-sm">
<div class="card-body d-flex justify-content-between">
<div>
<strong>${new Date(t.date).toLocaleString()}</strong><br>
<small>${t.type}</small><br>
<strong>${t.reference}</strong><br>
<small>User: ${t.user}</small>
</div>
<div class="text-end">
<button class="btn btn-sm btn-outline-primary mb-1"
onclick='viewDetails(${JSON.stringify(t)})'>View Details</button>
<div class="${t.amount>0?'text-success':'text-danger'} fw-bold">
${t.amount>0?'+':'-'}${Math.abs(t.amount).toFixed(2)} ETB
</div>
<span class="badge ${t.is_paid?'bg-success':'bg-warning text-dark'}">
${t.is_paid?'Paid':'Pending'}
</span>
</div>
</div>
</div>
</div>`;
});
}

function updateButtons() {
document.getElementById('showMoreBtn').style.display = hasMore ? '' : 'none';
document.getElementById('showLessBtn').style.display = currentPage > 1 ? '' : 'none';
}

function showMore(){ fetchPage(currentPage + 1, true); }
function showLess(){ fetchPage(1, false); }

function viewDetails(t){

const net = Math.abs(t.amount)/1.15;
const vat = net*0.15;
const gross = net+vat;

document.getElementById('uName').innerText = t.user;
document.getElementById('uPhone').innerText = t.user_phone || 'N/A';
document.getElementById('fileNum').innerText = t.file_number || 'N/A';
document.getElementById('plateNo').innerText = t.license_plate || 'N/A';
document.getElementById('skuVal').innerText = t.sku || 'N/A';
document.getElementById('netVal').innerText = net.toFixed(2)+' ETB';
document.getElementById('vatVal').innerText = vat.toFixed(2)+' ETB';
document.getElementById('grossVal').innerText = gross.toFixed(2)+' ETB';

new bootstrap.Modal(document.getElementById('txModal')).show();
}

function printReceipt(){
var frame = document.getElementById('printFrame');
if (!frame) {
    frame = document.createElement('iframe');
    frame.id = 'printFrame';
    frame.style.cssText = 'position:fixed;width:0;height:0;border:none;';
    document.body.appendChild(frame);
}
var clone = document.getElementById('printArea').cloneNode(true);
clone.querySelectorAll('.modal-footer, .btn-close').forEach(function(el){ el.remove(); });
var doc = frame.contentDocument || frame.contentWindow.document;
doc.open();
doc.write('<html><head><title>Receipt</title></head><body>' + clone.innerHTML + '</body></html>');
doc.close();
frame.contentWindow.focus();
frame.contentWindow.print();
}

fetchPage(1, false);

</script>

@endsection
